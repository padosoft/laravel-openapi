<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use LogicException;
use Padosoft\OpenApi\Contracts\IdempotencyStore;
use Padosoft\OpenApi\Problems\Problems;
use Throwable;

/**
 * Keeps records in the database of the business tables, in the same transaction as the change.
 *
 * On PostgreSQL the key is claimed with `pg_try_advisory_xact_lock`: a second request with a key
 * that is running is refused at once. Other databases claim it by inserting the row first: a second
 * request may wait for the first one to finish (MySQL, MariaDB) or be refused only after the
 * database's busy time (SQLite). See docs/idempotency.md.
 */
final class DatabaseIdempotencyStore implements IdempotencyStore
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly ?string $connection,
        private readonly string $table,
        private readonly int $ttl,
    ) {}

    public function execute(IdempotencyKey $key, string $fingerprint, Closure $work): IdempotencyResult
    {
        $connection = $this->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $hash = $key->hash();
            $record = $connection->getDriverName() === 'pgsql'
                ? $this->claimWithLock($connection, $hash)
                : $this->claimWithInsert($connection, $key, $fingerprint);

            if ($record !== null) {
                $result = $this->replay($record, $fingerprint);
                $connection->commit();

                return $result;
            }

            // A savepoint, so that the work can be undone while the record is kept.
            $connection->beginTransaction();
            $outcome = $work();

            if ($connection->transactionLevel() !== $level + 2) {
                throw new LogicException('The handler left a database transaction open or closed one it did not open.');
            }

            $outcome->keepChanges ? $connection->commit() : $connection->rollBack();

            $this->remember($connection, $key, $fingerprint, $outcome->answer);
            $connection->commit();

            return new IdempotencyResult($outcome->answer, false);
        } catch (Throwable $exception) {
            $connection->rollBack($level);

            throw $exception;
        }
    }

    /** Deletes expired records. Returns how many. */
    public function prune(): int
    {
        return $this->query($this->connection())->where('expires_at', '<=', Carbon::now()->getTimestamp())->delete();
    }

    private function claimWithLock(Connection $connection, string $hash): ?object
    {
        /** @var array{1: int} $lock */
        $lock = unpack('J', substr((string) hex2bin($hash), 0, 8));
        $row = $connection->selectOne('select pg_try_advisory_xact_lock(?) as locked', [$lock[1]], false);

        if (! is_object($row) || ! ((array) $row)['locked']) {
            throw Problems::idempotencyInProgress();
        }

        $record = $this->query($connection)->where('scope_hash', $hash)->first();

        if ($record === null) {
            return null;
        }

        if ($this->expired($record)) {
            $this->query($connection)->where('scope_hash', $hash)->delete();

            return null;
        }

        return $record;
    }

    private function claimWithInsert(Connection $connection, IdempotencyKey $key, string $fingerprint): ?object
    {
        $hash = $key->hash();

        try {
            $this->query($connection)->where('scope_hash', $hash)->where('expires_at', '<=', Carbon::now()->getTimestamp())->delete();

            if ($this->query($connection)->insertOrIgnore($this->row($key, $fingerprint, null)) === 1) {
                return null;
            }

            $record = $this->query($connection)->where('scope_hash', $hash)->lockForUpdate()->first();
        } catch (QueryException $exception) {
            if (preg_match('/database is locked|database table is locked|lock wait timeout|deadlock/i', $exception->getMessage()) === 1) {
                throw Problems::idempotencyInProgress();
            }

            throw $exception;
        }

        // A row without a status belongs to a request that has not committed its answer.
        if ($record === null || ((array) $record)['status'] === null) {
            throw Problems::idempotencyInProgress();
        }

        return $record;
    }

    private function remember(Connection $connection, IdempotencyKey $key, string $fingerprint, StoredAnswer $answer): void
    {
        $row = $this->row($key, $fingerprint, $answer);

        if ($connection->getDriverName() !== 'pgsql') {
            $this->query($connection)->where('scope_hash', $key->hash())->update($row);

            return;
        }

        try {
            $this->query($connection)->insert($row);
        } catch (UniqueConstraintViolationException) {
            // Only possible above READ COMMITTED, where the read can miss a record just committed.
            throw Problems::idempotencyInProgress();
        }
    }

    /** @return array<string, int|string|null> */
    private function row(IdempotencyKey $key, string $fingerprint, ?StoredAnswer $answer): array
    {
        $now = Carbon::now()->getTimestamp();

        return [
            'scope_hash' => $key->hash(),
            'tenant' => $key->tenant,
            'actor' => $key->actor,
            'api' => $key->api,
            'endpoint' => $key->endpoint,
            'idempotency_key' => $key->value,
            'fingerprint' => $fingerprint,
            'status' => $answer?->status,
            'headers' => $answer === null ? null : json_encode((object) $answer->headers, JSON_THROW_ON_ERROR),
            'body' => $answer?->body,
            'created_at' => $now,
            'expires_at' => $now + $this->ttl,
        ];
    }

    private function replay(object $record, string $fingerprint): IdempotencyResult
    {
        /** @var array{fingerprint: string, status: int|string, headers: string, body: ?string} $row */
        $row = (array) $record;

        if ($row['fingerprint'] !== $fingerprint) {
            throw Problems::idempotencyKeyReused();
        }

        /** @var array<string, string> $headers */
        $headers = json_decode($row['headers'], true, flags: JSON_THROW_ON_ERROR);

        return new IdempotencyResult(new StoredAnswer((int) $row['status'], $headers, $row['body']), true);
    }

    private function expired(object $record): bool
    {
        /** @var array{expires_at: int|string} $row */
        $row = (array) $record;

        return (int) $row['expires_at'] <= Carbon::now()->getTimestamp();
    }

    private function query(Connection $connection): Builder
    {
        return $connection->table($this->table)->useWritePdo();
    }

    private function connection(): Connection
    {
        $connection = $this->connections->connection($this->connection);

        if (! $connection instanceof Connection) {
            throw new LogicException('The idempotency store needs an Illuminate database connection.');
        }

        return $connection;
    }
}
