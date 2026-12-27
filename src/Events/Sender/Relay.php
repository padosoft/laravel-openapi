<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\UnresolvableTarget;
use Padosoft\OpenApi\Events\Security\UnsafeTarget;
use Padosoft\OpenApi\Events\Signature\EventSigner;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Transport\TransportFailure;
use Padosoft\OpenApi\Events\Transport\TransportResult;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends what is due in the outbox. Safe to run in several processes at once: a delivery is
 * leased to one of them before it is sent. Endpoints take turns, so that a slow one or a long
 * queue does not hold up the others.
 *
 * Delivery is at least once. A process that dies after sending leaves the lease to expire, and
 * the event is sent again with the same id. An attempt is counted when it is claimed, and a
 * delivery whose claims keep ending without a report is given up, so that one which crashes
 * the relay cannot do so for ever.
 *
 * No single delivery ends a run: what goes wrong with one, or in a listener of the events
 * dispatched about it, is logged and the others are still sent.
 */
final readonly class Relay
{
    /**
     * @param  \Closure(): EventSigner  $signer  the default signer, built only when needed
     * @param  int  $lease  seconds; longer than a slow name lookup plus the request timeout
     */
    public function __construct(
        private ConnectionResolverInterface $database,
        private EndpointGuard $guard,
        private WebhookTransport $transport,
        private \Closure $signer,
        private Encrypter $encrypter,
        private RetryPolicy $retry,
        private Dispatcher $dispatcher,
        private LoggerInterface $log,
        private ?string $connection = null,
        private int $lease = 120,
        private int $responseLimit = 4096,
        private int $maxUnfinishedClaims = 5,
    ) {}

    /**
     * One delivery for each endpoint that has one due, then round again.
     *
     * @param  int  $limit  most attempts in this run
     * @param  int  $perEndpoint  most attempts for one endpoint in this run
     * @return int the number of attempts made
     */
    public function run(int $limit = 100, int $perEndpoint = 10): int
    {
        $done = 0;
        $turns = [];

        do {
            $progress = false;
            $full = array_keys(array_filter($turns, static fn (int $n): bool => $n >= $perEndpoint));

            foreach ($this->dueEndpoints($full) as $endpoint) {
                if ($done >= $limit) {
                    return $done;
                }

                try {
                    if (($claimed = $this->claim($endpoint)) === null) {
                        continue;
                    }

                    // Counted before sending: a failure from here on may come after the send.
                    $turns[$endpoint] = ($turns[$endpoint] ?? 0) + 1;
                    $done++;
                    $progress = true;
                    $this->attempt(...$claimed);
                } catch (Throwable $unexpected) {
                    // The endpoint waits for the next run; a lease that was taken runs out.
                    $turns[$endpoint] = $perEndpoint;
                    $this->log->error('Webhook delivery could not be processed.', [
                        'endpoint' => $endpoint, 'exception' => $unexpected::class,
                    ]);
                }
            }
        } while ($progress);

        return $done;
    }

    /**
     * The endpoints with something to send, the longest waiting first.
     *
     * @param  list<int>  $except
     * @return list<int>
     */
    private function dueEndpoints(array $except): array
    {
        $ids = $this->due(Carbon::now()->getTimestamp())
            ->whereNotIn('endpoint_id', $except)
            ->groupBy('endpoint_id')
            ->orderByRaw('min(next_attempt_at), min(id)')
            ->pluck('endpoint_id')
            ->all();

        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
    }

    /** Deliveries that are due, not leased, and for an active endpoint. */
    private function due(int $now): Builder
    {
        return $this->db()->table('openapi_webhook_deliveries')
            ->where('status', 'pending')
            ->where('next_attempt_at', '<=', $now)
            ->where($this->free($now))
            ->whereIn('endpoint_id', static function (Builder $query): void {
                $query->select('id')->from('openapi_webhook_endpoints')->where('active', true);
            });
    }

    /** @return \Closure(Builder): void */
    private function free(int $now): \Closure
    {
        return static function (Builder $query) use ($now): void {
            $query->whereNull('locked_until')->orWhere('locked_until', '<=', $now);
        };
    }

    /**
     * Leases the next due delivery of an endpoint and counts the attempt. Deliveries with too
     * many unfinished claims are given up on the way.
     *
     * @return array{0: array<array-key, mixed>, 1: string}|null the delivery row and our lease token
     */
    private function claim(int $endpoint): ?array
    {
        $connection = $this->db();

        while (true) {
            $claimed = $connection->transaction(function () use ($connection, $endpoint): array|false|null {
                $now = Carbon::now()->getTimestamp();

                // Other processes skip a locked row instead of waiting for it. SQLite ignores
                // this; there the conditional update below decides.
                $row = $this->due($now)
                    ->where('endpoint_id', $endpoint)
                    ->orderBy('next_attempt_at')->orderBy('id')
                    ->lock($connection->getDriverName() === 'sqlite' ? false : 'for update skip locked')
                    ->first();

                if ($row === null) {
                    return null;
                }

                $row = (array) $row;
                $token = bin2hex(random_bytes(16));
                $unfinished = Row::int($row, 'unfinished_claims');
                $abandon = $unfinished >= $this->maxUnfinishedClaims;
                $attempts = Row::int($row, 'attempts');

                $changes = $abandon
                    ? ['status' => 'failed', 'finished_at' => $now, 'lock_token' => null, 'locked_until' => null]
                    : [
                        'attempts' => $attempts + 1,
                        'unfinished_claims' => $unfinished + 1,
                        'first_attempt_at' => $row['first_attempt_at'] ?? $now,
                        'lock_token' => $token,
                        'locked_until' => $now + $this->lease,
                    ];

                $taken = $connection->table('openapi_webhook_deliveries')
                    ->where('id', Row::int($row, 'id'))->where('status', 'pending')->where($this->free($now))
                    ->update($changes);

                if ($taken !== 1) {
                    return false;
                }

                if ($unfinished > 0) {
                    $connection->table('openapi_webhook_attempts')->insert([
                        'delivery_id' => Row::int($row, 'id'),
                        'number' => $attempts,
                        'attempted_at' => $now,
                        'outcome' => ($abandon ? Outcome::Abandoned : Outcome::Unfinished)->value,
                        'duration_ms' => 0,
                    ]);
                }

                return [array_merge($row, $changes), $abandon ? null : $token];
            }, 5);

            if ($claimed === null) {
                return null;
            }

            if ($claimed === false) {
                continue;
            }

            [$row, $token] = $claimed;

            if ($token !== null) {
                return [$row, $token];
            }

            $this->announce(new DeliveryFailed(
                Row::int($row, 'id'), Row::int($row, 'endpoint_id'), Row::string($row, 'event_id'), Outcome::Abandoned,
            ));
        }
    }

    /** @param array<array-key, mixed> $delivery */
    private function attempt(array $delivery, string $token): void
    {
        $started = hrtime(true);
        $response = null;
        $error = null;

        try {
            $response = $this->send($delivery);
            $outcome = match (true) {
                $response->status >= 200 && $response->status < 300 => Outcome::Delivered,
                $response->status === 410 => Outcome::Gone,
                $response->status === 401 => Outcome::Unauthorized,
                $response->status === 429, $response->status === 503 => Outcome::Throttled,
                $response->status >= 500 => Outcome::ServerError,
                // Redirects are not followed, so they are a wrong setup like the other 4xx.
                default => Outcome::Rejected,
            };
        } catch (UnsafeTarget) {
            $outcome = Outcome::UnsafeTarget;
        } catch (UnresolvableTarget) {
            [$outcome, $error] = [Outcome::NoAnswer, 'unresolvable_host'];
        } catch (TransportFailure $failure) {
            [$outcome, $error] = [Outcome::NoAnswer, $failure->getMessage()];
        } catch (Throwable $unexpected) {
            // The class only: a message could carry a secret.
            [$outcome, $error] = [Outcome::InternalError, $unexpected::class];
            $this->log->error('Webhook delivery failed inside this application.', ['exception' => $unexpected::class]);
        }

        $this->finish($delivery, $token, $outcome, $response, $error, intdiv(hrtime(true) - $started, 1_000_000));
    }

    /** @param array<array-key, mixed> $delivery */
    private function send(array $delivery): TransportResult
    {
        $endpoint = (array) $this->db()->table('openapi_webhook_endpoints')->where('id', Row::int($delivery, 'endpoint_id'))->first();

        // Resolved and checked again for every attempt: DNS may have changed since registration.
        $target = $this->guard->inspect(Row::string($endpoint, 'url'));
        $body = Row::string($delivery, 'payload');

        if (($endpoint['secret'] ?? null) !== null) {
            $secret = $this->encrypter->decrypt(Row::string($endpoint, 'secret'));
            $signer = HttpSigner::hmac(
                Row::string($endpoint, 'key_id'),
                is_string($secret) ? $secret : throw new InvalidArgumentException('Unreadable secret.'),
            );
        } else {
            $signer = ($this->signer)();
        }

        // A new signature for every attempt; the event id in the body stays.
        $headers = $signer->sign('POST', $target->url, CloudEvent::MEDIA_TYPE, $body);

        return $this->transport->send('POST', $target, $headers, $body, $this->responseLimit);
    }

    /** @param array<array-key, mixed> $delivery */
    private function finish(
        array $delivery,
        string $token,
        Outcome $outcome,
        ?TransportResult $response,
        ?string $error,
        int $duration,
    ): void {
        $id = Row::int($delivery, 'id');
        $endpointId = Row::int($delivery, 'endpoint_id');
        $now = Carbon::now()->getTimestamp();
        // Both were set when the delivery was claimed.
        $attempts = Row::int($delivery, 'attempts');
        $clientErrors = Row::int($delivery, 'client_errors') + ($outcome->isClientError() ? 1 : 0);
        $first = Row::int($delivery, 'first_attempt_at');
        // Any other answer starts the time allowed for 401 again. No answer changes nothing.
        $since = ($delivery['first_unauthorized_at'] ?? null) === null ? null : Row::int($delivery, 'first_unauthorized_at');
        $unauthorizedSince = match (true) {
            $outcome === Outcome::Unauthorized => $since ?? $now,
            $response === null => $since,
            default => null,
        };

        $next = $outcome === Outcome::Delivered || $outcome === Outcome::Gone ? null : $this->retry->next(
            $outcome, $attempts, $clientErrors, $first, $now,
            $outcome === Outcome::Throttled ? $this->retryAfter($response?->headers['retry-after'] ?? null, $now) : null,
            $unauthorizedSince,
        );
        $status = match (true) {
            $outcome === Outcome::Delivered => 'delivered',
            $next === null => 'failed',
            default => 'pending',
        };

        $connection = $this->db();

        $owned = $connection->transaction(function () use (
            $connection, $id, $token, $outcome, $response, $error, $duration, $now, $attempts, $clientErrors, $unauthorizedSince, $next, $status,
        ): bool {
            // The endpoint may have been deleted while we were sending. The lock keeps the
            // delivery there until the attempt is stored.
            if ($connection->table('openapi_webhook_deliveries')->where('id', $id)->lockForUpdate()->value('id') === null) {
                return false;
            }

            $connection->table('openapi_webhook_attempts')->insert([
                'delivery_id' => $id,
                'number' => $attempts,
                'attempted_at' => $now,
                'outcome' => $outcome->value,
                'status_code' => $response?->status,
                'error' => $error === null ? null : substr($error, 0, 191),
                'duration_ms' => $duration,
                'response_extract' => $outcome === Outcome::Delivered ? null : $this->extract($response?->body),
            ]);

            // Only while the lease is still ours.
            return $connection->table('openapi_webhook_deliveries')->where('id', $id)->where('lock_token', $token)->update([
                'status' => $status,
                'unfinished_claims' => 0,
                'client_errors' => $clientErrors,
                'first_unauthorized_at' => $unauthorizedSince,
                'next_attempt_at' => $next ?? $now,
                'finished_at' => $next === null ? $now : null,
                'lock_token' => null,
                'locked_until' => null,
            ]) === 1;
        }, 5);

        if (! $owned) {
            return;
        }

        if ($outcome === Outcome::Gone) {
            $this->disable($endpointId, 'gone');
            $this->announce(new EndpointDisabled($endpointId, 'gone'));
        }

        if ($status === 'failed') {
            $this->announce(new DeliveryFailed($id, $endpointId, Row::string($delivery, 'event_id'), $outcome));
        }
    }

    private function announce(DeliveryFailed|EndpointDisabled $event): void
    {
        try {
            $this->dispatcher->dispatch($event);
        } catch (Throwable $failure) {
            $this->log->error('A listener of a webhook event failed.', ['event' => $event::class, 'exception' => $failure::class]);
        }
    }

    /** Stops deliveries to an endpoint that is gone and gives up on the ones waiting. */
    private function disable(int $endpoint, string $reason): void
    {
        $now = Carbon::now()->getTimestamp();
        $connection = $this->db();

        $connection->transaction(function () use ($connection, $endpoint, $reason, $now): void {
            $connection->table('openapi_webhook_endpoints')->where('id', $endpoint)
                ->update(['active' => false, 'disabled_at' => $now, 'disabled_reason' => $reason]);
            $connection->table('openapi_webhook_deliveries')->where('endpoint_id', $endpoint)->where('status', 'pending')
                ->update(['status' => 'failed', 'finished_at' => $now, 'lock_token' => null, 'locked_until' => null]);
        });
    }

    /** Retry-After in seconds or as an HTTP date (RFC 9110 section 10.2.3). */
    private function retryAfter(?string $value, int $now): ?int
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/^\d{1,9}$/D', $value) === 1) {
            return (int) $value;
        }

        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));

        return $date === false ? null : max(0, $date->getTimestamp() - $now);
    }

    /** At most 200 characters of the answer, without control characters and safe to put in HTML. */
    private function extract(?string $body): ?string
    {
        if ($body === null || $body === '') {
            return null;
        }

        $text = mb_substr(mb_scrub(substr($body, 0, 800), 'UTF-8'), 0, 200, 'UTF-8');

        return htmlspecialchars((string) preg_replace('/[\p{C}]+/u', ' ', $text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function db(): Connection
    {
        $connection = $this->database->connection($this->connection);

        return $connection instanceof Connection ? $connection : throw new InvalidArgumentException('Not a database connection.');
    }
}
