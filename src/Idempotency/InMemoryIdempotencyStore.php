<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

use Closure;
use Illuminate\Support\Carbon;
use Padosoft\OpenApi\Contracts\IdempotencyStore;
use Padosoft\OpenApi\Problems\Problems;

/**
 * For tests. It lives in one process and has no transaction: changes made by work that fails or
 * that asks for them to be undone stay in place.
 */
final class InMemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, array{fingerprint: string, answer: StoredAnswer, expiresAt: int}> */
    private array $records = [];

    /** @var array<string, true> */
    private array $running = [];

    public function __construct(private readonly int $ttl = 86400) {}

    public function execute(IdempotencyKey $key, string $fingerprint, Closure $work): IdempotencyResult
    {
        $hash = $key->hash();

        if (isset($this->running[$hash])) {
            throw Problems::idempotencyInProgress();
        }

        $record = $this->records[$hash] ?? null;

        if ($record !== null && $record['expiresAt'] > Carbon::now()->getTimestamp()) {
            if ($record['fingerprint'] !== $fingerprint) {
                throw Problems::idempotencyKeyReused();
            }

            return new IdempotencyResult($record['answer'], true);
        }

        $this->running[$hash] = true;

        try {
            $answer = $work()->answer;
        } finally {
            unset($this->running[$hash]);
        }

        $this->records[$hash] = ['fingerprint' => $fingerprint, 'answer' => $answer, 'expiresAt' => Carbon::now()->getTimestamp() + $this->ttl];

        return new IdempotencyResult($answer, false);
    }
}
