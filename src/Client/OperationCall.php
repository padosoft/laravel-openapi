<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use Closure;
use Illuminate\Support\Sleep;

/**
 * A call to an endpoint that starts long work. The request is already sent.
 *
 * @template TResult
 */
final readonly class OperationCall
{
    private const POLL_MS = 2000;

    /** Keeps a server that asks for no wait from being asked without pause. */
    private const MIN_POLL_MS = 1000;

    /** Failures of one read that say nothing about the work. */
    private const PASSING = [408, 429, 502, 503, 504];

    private const MAX_FAILURES = 5;

    /** @param  Closure(mixed): TResult  $decode */
    public function __construct(
        private Connection $connection,
        private RawAnswer $first,
        private Closure $decode,
        private ?CallOptions $options = null,
    ) {}

    /** Where the operation, or the proposal, can be read. */
    public function location(): ?string
    {
        return $this->first->headers['location'] ?? null;
    }

    /**
     * Waits until the work ends and gives its result. Giving up does not cancel the work.
     *
     * @param  (Closure(OperationState): mixed)|null  $onProgress  Called with the first state, then when status or progress change.
     * @param  float  $timeout  Seconds to wait at most.
     * @return TResult
     *
     * @throws OperationFailed
     * @throws OperationCancelled
     * @throws ApprovalRequired When a person must approve the action first.
     * @throws ApiError
     * @throws ConnectionError With reason `timeout` when the time is up.
     */
    public function wait(?Closure $onProgress = null, float $timeout = 300): mixed
    {
        $endpoint = $this->first->endpoint;
        $proposal = $this->first->proposal();

        if ($proposal !== null) {
            throw new ApprovalRequired($endpoint->id, $proposal, $this->location());
        }

        $deadline = $this->connection->now() + $timeout * 1000;
        $location = $this->location()
            ?? throw new ConnectionError($endpoint->id, ConnectionError::UNEXPECTED_ANSWER, 'Expected a Location header.');
        $url = $this->connection->resolve($endpoint, $location, $this->first->url);
        $delay = $this->delayAfter($this->first, self::POLL_MS);
        $body = $this->first->body;
        $seen = null;

        while (true) {
            $state = $this->connection->decode($endpoint, static fn (): OperationState => OperationState::from($body));
            $now = json_encode([$state->status, $state->progress]);

            if ($now !== $seen) {
                $seen = $now;
                $onProgress?->__invoke($state);
            }

            if ($state->status === 'succeeded') {
                return $this->connection->decode($endpoint, fn (): mixed => ($this->decode)($state->result));
            }

            if ($state->status === 'cancelled') {
                throw new OperationCancelled($endpoint->id, $state);
            }

            if ($state->status === 'failed') {
                throw new OperationFailed($endpoint->id, $state);
            }

            $answer = $this->next($url, $delay, $deadline);
            $delay = $this->delayAfter($answer, $delay);
            $body = $answer->body;
        }
    }

    /** Waits and reads the operation, again after a failure that passes. */
    private function next(string $url, int $delay, float $deadline): RawAnswer
    {
        $endpoint = $this->first->endpoint;
        $wait = $delay;

        for ($failures = 1; ; $failures++) {
            if ($this->connection->now() + $wait >= $deadline) {
                throw new ConnectionError($endpoint->id, ConnectionError::TIMEOUT, 'The operation did not end in time.');
            }

            Sleep::usleep($wait * 1000);

            try {
                return $this->connection->read($endpoint, $url, max(0.001, ($deadline - $this->connection->now()) / 1000), $this->options);
            } catch (ApiError $error) {
                if ($failures >= self::MAX_FAILURES || ! in_array($error->status, self::PASSING, true)) {
                    throw $error;
                }

                // The server's own wait, for this try only.
                $wait = $error->retryAfter === null ? $delay
                    : max(self::MIN_POLL_MS, (int) ($error->retryAfter->getTimestamp() * 1000 - $this->connection->now()));
            } catch (ConnectionError $error) {
                if ($failures >= self::MAX_FAILURES || $error->reason === ConnectionError::UNEXPECTED_ANSWER) {
                    throw $error;
                }
            }
        }
    }

    private function delayAfter(RawAnswer $answer, int $before): int
    {
        $value = $answer->headers['retry-after'] ?? '';

        return preg_match('/^\d{1,6}$/', $value) === 1 ? max(self::MIN_POLL_MS, (int) $value * 1000) : $before;
    }
}
