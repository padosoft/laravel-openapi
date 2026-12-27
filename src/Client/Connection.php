<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use Closure;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Padosoft\OpenApi\Data\Data;
use stdClass;
use Throwable;

/**
 * Sends the requests of a generated client: authentication, safe retries, idempotency keys and
 * typed failures. Redirects are never followed, so credentials stay on the origin of the API.
 */
final readonly class Connection
{
    /** Failures after which the server may have done the work. */
    private const UNCERTAIN = [408, 502, 503, 504];

    private string $baseUrl;

    /**
     * @param  string  $baseUrl  Address of the API with its version: `https://api.example/v1`.
     * @param  (Closure(): ?string)|null  $token  Gives the bearer token of each request.
     * @param  (Closure(): mixed)|null  $refresh  Gets a new token after a 401. The request is then sent once more.
     * @param  (Closure(ApiError): mixed)|null  $onStepUp  The server asks for a stronger sign-in.
     * @param  array<string, string>  $headers  Sent with every request.
     * @param  int  $attempts  Tries in total, the first one included.
     * @param  float  $timeout  Seconds for a whole call, waits included.
     */
    public function __construct(
        string $baseUrl,
        private ?Closure $token = null,
        private ?Closure $refresh = null,
        private ?Closure $onStepUp = null,
        private array $headers = [],
        private int $attempts = 3,
        private float $timeout = 30,
        private int $baseDelayMs = 300,
        private int $maxDelayMs = 10_000,
        private ?Factory $http = null,
    ) {
        if (preg_match('#^https?://[^/?\#@\s]+(/[^?\#\s]*)?$#i', $baseUrl) !== 1) {
            throw new InvalidArgumentException('The base URL must be an http or https address without user, query or fragment.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Calls an endpoint.
     *
     * @param  string|null  $ifMatch  The `ETag` of the version that was read.
     * @param  array<string, string|null>  $override  Query fields that replace those of `$query`.
     *
     * @throws ApiError
     * @throws ConnectionError
     * @throws InvalidArgumentException For an idempotency key on an endpoint that takes none.
     */
    public function call(
        ClientEndpoint $endpoint,
        ?Data $params = null,
        ?Data $query = null,
        ?Data $headers = null,
        mixed $body = null,
        ?CallOptions $options = null,
        ?string $ifMatch = null,
        array $override = [],
    ): RawAnswer {
        $options ??= new CallOptions;

        // A key makes a POST look safe to repeat, which only the server can promise.
        if ($options->idempotencyKey !== null && ! $endpoint->idempotent) {
            throw new InvalidArgumentException("\"{$endpoint->id}\" takes no idempotency key: the server would not know a repeated request.");
        }

        $search = [...Encode::fields($query), ...array_filter($override, static fn (?string $value): bool => $value !== null)];
        $url = $this->baseUrl.Encode::path($endpoint->path, $params).Encode::query($search);

        $sent = [...$this->lower($this->headers), ...$this->lower($options->headers)];

        foreach (Encode::fields($headers) as $name => $value) {
            $text = Encode::text($value);

            if ($text !== null) {
                $sent[strtolower((string) $name)] = $text;
            }
        }

        if ($ifMatch !== null) {
            $sent['if-match'] = $ifMatch;
        }

        // The option wins over a header, and a header wins over a made key.
        $key = $options->idempotencyKey
            ?? ($endpoint->idempotent && ! isset($sent['idempotency-key']) ? (string) Str::uuid() : null);

        if ($key !== null) {
            $sent['idempotency-key'] = '"'.addcslashes($key, '"\\').'"';
        }

        $content = $body === null ? null : Encode::json($body);

        if ($content !== null) {
            $sent['content-type'] = $endpoint->method === 'PATCH' ? 'application/merge-patch+json' : 'application/json';
        }

        return $this->perform($endpoint, $url, $sent, $content, $options->timeout ?? $this->timeout, $this->attempts);
    }

    /**
     * Makes the typed answer of a call.
     *
     * @template T
     *
     * @param  Closure(mixed, int): T  $decode
     * @return Result<T>
     *
     * @throws ApprovalRequired When a person must approve the action first.
     * @throws ConnectionError When the answer does not have the declared type.
     */
    public function result(RawAnswer $answer, Closure $decode): Result
    {
        $proposal = $answer->proposal();

        if ($proposal !== null) {
            throw new ApprovalRequired($answer->endpoint->id, $proposal, $answer->headers['location'] ?? null);
        }

        return new Result($this->decode($answer->endpoint, fn (): mixed => $decode($answer->body, $answer->status)), $answer->status, $answer->headers);
    }

    /**
     * Runs a decoder, and reports a wrong value as an unexpected answer.
     *
     * @template T
     *
     * @param  Closure(): T  $decode
     * @return T
     */
    public function decode(ClientEndpoint $endpoint, Closure $decode): mixed
    {
        try {
            return $decode();
        } catch (Throwable $error) {
            throw new ConnectionError($endpoint->id, ConnectionError::UNEXPECTED_ANSWER, $error->getMessage(), $error);
        }
    }

    /**
     * An address the server gave, resolved against the request. It must be on the origin of the
     * API, because the credentials go with the request.
     */
    public function resolve(ClientEndpoint $endpoint, string $address, string $from): string
    {
        try {
            $base = new Uri($this->baseUrl);
            $url = UriResolver::resolve(new Uri($from), new Uri($address));
        } catch (Throwable $error) {
            throw new ConnectionError($endpoint->id, ConnectionError::UNEXPECTED_ANSWER, 'The server gave an address that cannot be read.', $error);
        }

        if ($url->getScheme() !== $base->getScheme() || $url->getHost() !== $base->getHost()
            || $url->getPort() !== $base->getPort() || $url->getUserInfo() !== '') {
            throw new ConnectionError($endpoint->id, ConnectionError::UNEXPECTED_ANSWER, "Refused to follow \"$url\" off the API.");
        }

        return (string) $url;
    }

    /** Reads an address of the API once, such as an operation. */
    public function read(ClientEndpoint $endpoint, string $url, float $timeout, ?CallOptions $options = null): RawAnswer
    {
        $sent = [...$this->lower($this->headers), ...$this->lower($options->headers ?? [])];
        unset($sent['idempotency-key'], $sent['if-match'], $sent['content-type']);

        return $this->perform(new ClientEndpoint($endpoint->id, 'GET', '', [200, 202]), $url, $sent, null, $timeout, 1);
    }

    /** @param  array<string, string>  $headers */
    private function perform(ClientEndpoint $endpoint, string $url, array $headers, ?string $content, float $timeout, int $attempts): RawAnswer
    {
        $headers['accept'] ??= 'application/json, application/problem+json';
        $conditional = isset($headers['if-match']);
        $hasKey = $endpoint->idempotent && isset($headers['idempotency-key']);
        // A retry after a lost answer would report 412 for a change that worked.
        $repeatable = ! $conditional && (in_array($endpoint->method, ['GET', 'HEAD', 'PUT', 'DELETE'], true) || ($endpoint->method === 'POST' && $hasKey));
        $busy = $repeatable || $conditional || $endpoint->method === 'PATCH';
        $ownToken = ! isset($headers['authorization']);
        $refreshed = false;
        $deadline = $this->now() + $timeout * 1000;

        for ($attempt = 1; ;) {
            $token = $ownToken && $this->token !== null ? ($this->token)() : null;
            $remaining = ($deadline - $this->now()) / 1000;

            if ($remaining <= 0) {
                throw new ConnectionError($endpoint->id, ConnectionError::TIMEOUT);
            }

            try {
                $response = $this->send(
                    $endpoint->method,
                    $url,
                    $token === null || $token === '' ? $headers : [...$headers, 'authorization' => "Bearer $token"],
                    $content,
                    $remaining,
                );
            } catch (ConnectionException $error) {
                if (str_contains($error->getMessage(), 'cURL error 28')) {
                    throw new ConnectionError($endpoint->id, ConnectionError::TIMEOUT, '', $error);
                }

                if ($repeatable && $attempt < $attempts && $this->pause($attempt, 0, $deadline)) {
                    $attempt++;

                    continue;
                }

                throw new ConnectionError($endpoint->id, ConnectionError::NETWORK, '', $error);
            }

            $status = $response->status();

            if (in_array($status, $endpoint->statuses, true) || ($endpoint->approval && $status === 202)) {
                return new RawAnswer($endpoint, $status, $this->body($endpoint, $response), $this->headersOf($response), $url);
            }

            $error = $this->failure($endpoint, $response);
            $code = $error instanceof ApiError ? $error->errorCode : '';

            if ($error instanceof ApiError && ($code === 'step_up_required' || $code === 'stepUpRequired')) {
                $this->onStepUp?->__invoke($error);

                throw $error;
            }

            if ($status === 401 && $ownToken && ! $refreshed && $this->refresh !== null && $this->refreshed()) {
                $refreshed = true;

                continue;
            }

            $again = ($status === 429 && $busy)
                || (in_array($status, self::UNCERTAIN, true) && $repeatable)
                || (! $conditional && $hasKey && ($code === 'idempotency_in_progress' || $code === 'idempotencyInProgress'));

            if ($again && $attempt < $attempts && $this->pause($attempt, $this->retryAfterMs($response), $deadline)) {
                $attempt++;

                continue;
            }

            throw $error;
        }
    }

    private function refreshed(): bool
    {
        try {
            $this->refresh?->__invoke();

            return true;
        } catch (Throwable) {
            // The caller gets the 401 that asked for the new token.
            return false;
        }
    }

    /** @param  array<string, string>  $headers */
    private function send(string $method, string $url, array $headers, ?string $content, float $timeout): Response
    {
        $request = ($this->http ?? app(Factory::class))
            ->withoutRedirecting()
            ->timeout($timeout)
            ->connectTimeout(min(10.0, $timeout))
            // `withBody` names the content type: a second header would repeat it.
            ->withHeaders(array_diff_key($headers, ['content-type' => true]));

        if ($content !== null) {
            $request = $request->withBody($content, $headers['content-type']);
        }

        /** @var Response $response */
        $response = $request->send($method, $url);

        return $response;
    }

    /**
     * Waits before the next try: exponential backoff with full jitter, or `Retry-After` when it
     * is longer. False when the wait would pass the time limit.
     */
    private function pause(int $attempt, int $asked, float $deadline): bool
    {
        $ceiling = (int) min($this->maxDelayMs, $this->baseDelayMs * 2 ** ($attempt - 1));
        $ms = max(random_int(0, max(0, $ceiling)), $asked);

        if ($this->now() + $ms >= $deadline) {
            return false;
        }

        Sleep::usleep($ms * 1000);

        return true;
    }

    /** Milliseconds, from the clock of the framework so that tests can move it. */
    public function now(): float
    {
        return (float) Carbon::now()->getPreciseTimestamp(3);
    }

    public function retryAfterMs(Response $response): int
    {
        $value = trim($response->header('Retry-After'));

        if (preg_match('/^\d{1,9}$/', $value) === 1) {
            return (int) $value * 1000;
        }

        $time = $value === '' ? false : strtotime($value);

        return $time === false ? 0 : max(0, (int) ($time * 1000 - $this->now()));
    }

    private function body(ClientEndpoint $endpoint, Response $response): mixed
    {
        if ($response->body() === '') {
            return null;
        }

        try {
            return json_decode($response->body(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new ConnectionError($endpoint->id, ConnectionError::UNEXPECTED_ANSWER, 'The body is not JSON.', $error);
        }
    }

    private function failure(ClientEndpoint $endpoint, Response $response): ApiError|ConnectionError
    {
        $status = $response->status();
        $problem = json_decode($response->body(), false);

        if (! $problem instanceof stdClass || ! is_string($problem->code ?? null) || ! isset($problem->status)) {
            return new ConnectionError($endpoint->id, ConnectionError::UNEXPECTED_ANSWER, "Status $status.");
        }

        $after = $response->header('Retry-After') === '' ? null
            : (new DateTimeImmutable('@'.(int) (($this->now() + $this->retryAfterMs($response)) / 1000)));
        $class = $endpoint->errors[$problem->code] ?? GenericApiError::class;

        try {
            return new $class($endpoint->id, $status, $problem, $after);
        } catch (Throwable) {
            // The details do not have the declared shape: the failure still reaches the caller.
            return new GenericApiError($endpoint->id, $status, $problem, $after);
        }
    }

    /** @return array<string, string> */
    private function headersOf(Response $response): array
    {
        $headers = [];

        foreach (array_keys($response->headers()) as $name) {
            $headers[strtolower((string) $name)] = $response->header((string) $name);
        }

        return $headers;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function lower(array $headers): array
    {
        return array_change_key_case($headers, CASE_LOWER);
    }
}
