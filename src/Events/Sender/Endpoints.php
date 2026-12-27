<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\UnresolvableTarget;
use Padosoft\OpenApi\Events\Security\UnsafeTarget;
use SensitiveParameter;

/**
 * The customers' endpoints. Every operation is within one scope: the id of another scope's
 * endpoint does nothing.
 */
final readonly class Endpoints
{
    public function __construct(
        private ConnectionResolverInterface $database,
        private EndpointGuard $guard,
        private Encrypter $encrypter,
        private ?string $connection = null,
    ) {}

    /**
     * @param  list<string>  $eventTypes  wire types, or "*" for all
     * @param  string|null  $hmacSecret  set it, with a key id, for a receiver that cannot do Ed25519
     *
     * @throws UnsafeTarget
     * @throws UnresolvableTarget
     */
    public function register(
        Scope $scope,
        string $url,
        array $eventTypes,
        ?string $hmacKeyId = null,
        #[SensitiveParameter] ?string $hmacSecret = null,
    ): int {
        if (($hmacKeyId === null) !== ($hmacSecret === null) || ($hmacSecret !== null && strlen($hmacSecret) < 32)) {
            throw new InvalidArgumentException('HMAC needs a key id and a secret of at least 32 bytes.');
        }

        $this->guard->inspect($url);

        return $this->db()->table('openapi_webhook_endpoints')->insertGetId([
            'scope' => $scope->key,
            'url' => $url,
            'event_types' => json_encode($eventTypes, JSON_THROW_ON_ERROR),
            'key_id' => $hmacKeyId,
            'secret' => $hmacSecret === null ? null : $this->encrypter->encrypt($hmacSecret),
            'active' => true,
            'created_at' => Carbon::now()->getTimestamp(),
        ]);
    }

    /** @return list<Endpoint> */
    public function all(Scope $scope): array
    {
        $endpoints = [];

        foreach ($this->db()->table('openapi_webhook_endpoints')->where('scope', $scope->key)->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $types = json_decode(Row::string($row, 'event_types'), true);
            $reason = $row['disabled_reason'] ?? null;
            $endpoints[] = new Endpoint(
                Row::int($row, 'id'),
                Row::string($row, 'url'),
                is_array($types) ? array_values(array_filter($types, is_string(...))) : [],
                (bool) $row['active'],
                is_string($reason) ? $reason : null,
            );
        }

        return $endpoints;
    }

    /** Stops deliveries. The waiting ones are kept for resume(); new events are not added. */
    public function pause(Scope $scope, int $id): bool
    {
        return $this->one($scope, $id)->where('active', true)->update([
            'active' => false, 'disabled_at' => Carbon::now()->getTimestamp(), 'disabled_reason' => 'paused',
        ]) === 1;
    }

    /** Also brings back an endpoint that was disabled because it answered 410. */
    public function resume(Scope $scope, int $id): bool
    {
        return $this->one($scope, $id)->where('active', false)->update([
            'active' => true, 'disabled_at' => null, 'disabled_reason' => null,
        ]) === 1;
    }

    /** Puts the failed deliveries of an endpoint back in the queue. Returns how many. */
    public function retry(Scope $scope, int $id): int
    {
        if (! $this->one($scope, $id)->exists()) {
            return 0;
        }

        return $this->db()->table('openapi_webhook_deliveries')->where('endpoint_id', $id)->where('status', 'failed')->update([
            'status' => 'pending',
            'attempts' => 0,
            'client_errors' => 0,
            'unfinished_claims' => 0,
            'first_attempt_at' => null,
            'first_unauthorized_at' => null,
            'next_attempt_at' => Carbon::now()->getTimestamp(),
            'finished_at' => null,
        ]);
    }

    /** Removes an endpoint with its deliveries and their attempts. */
    public function delete(Scope $scope, int $id): bool
    {
        return $this->db()->transaction(function () use ($scope, $id): bool {
            if (! $this->one($scope, $id)->exists()) {
                return false;
            }

            // In this order: the application may not enforce foreign keys.
            $this->db()->table('openapi_webhook_attempts')->whereIn('delivery_id', static function (Builder $query) use ($id): void {
                $query->select('id')->from('openapi_webhook_deliveries')->where('endpoint_id', $id);
            })->delete();
            $this->db()->table('openapi_webhook_deliveries')->where('endpoint_id', $id)->delete();

            return $this->one($scope, $id)->delete() === 1;
        });
    }

    private function one(Scope $scope, int $id): Builder
    {
        return $this->db()->table('openapi_webhook_endpoints')->where('id', $id)->where('scope', $scope->key);
    }

    private function db(): ConnectionInterface&Connection
    {
        $connection = $this->database->connection($this->connection);

        return $connection instanceof Connection
            ? $connection
            : throw new InvalidArgumentException('Not a database connection.');
    }
}
