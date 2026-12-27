<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

/** When to try again. Waits are in seconds. */
final readonly class RetryPolicy
{
    /** About three days in total. */
    public const DEFAULT_BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200];

    private const MIN_RETRY_AFTER = 5;

    /** @param non-empty-list<int> $backoff the last wait repeats */
    public function __construct(
        public array $backoff = self::DEFAULT_BACKOFF,
        public int $maxAge = 259_200,
        public int $clientErrorAttempts = 4,
        public int $unauthorizedMaxAge = 86_400,
    ) {}

    /**
     * The time of the next attempt, or null to give up.
     *
     * @param  int  $attempts  made so far, this one included
     * @param  int  $clientErrors  of those, answers that blame the request or the address
     * @param  int|null  $unauthorizedSince  the time of the first 401, which may repair itself for a day
     */
    public function next(
        Outcome $outcome,
        int $attempts,
        int $clientErrors,
        int $firstAttemptAt,
        int $now,
        ?int $retryAfter = null,
        ?int $unauthorizedSince = null,
    ): ?int {
        $deadline = $firstAttemptAt + $this->maxAge;

        if ($outcome === Outcome::Unauthorized) {
            $deadline = min($deadline, ($unauthorizedSince ?? $now) + $this->unauthorizedMaxAge);
        }

        if (($outcome->isClientError() && $clientErrors >= $this->clientErrorAttempts) || $now >= $deadline) {
            return null;
        }

        $wait = $retryAfter !== null
            ? max(self::MIN_RETRY_AFTER, $retryAfter)
            : $this->backoff[min(max($attempts, 1), count($this->backoff)) - 1];

        // The last attempt happens at the deadline, not after it.
        return min($now + $wait, $deadline);
    }
}
