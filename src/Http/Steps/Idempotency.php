<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Padosoft\OpenApi\Contracts\IdempotencyStore;
use Padosoft\OpenApi\Definition\IdempotencyMode;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Idempotency\Fingerprint;
use Padosoft\OpenApi\Idempotency\IdempotencyKey;
use Padosoft\OpenApi\Idempotency\IdempotentOutcome;
use Padosoft\OpenApi\Idempotency\KeyHeader;
use Padosoft\OpenApi\Idempotency\StoredAnswer;
use Padosoft\OpenApi\Problems\ExceptionMapper;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Problems\ProblemRenderer;
use Padosoft\OpenApi\Problems\Problems;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Runs everything after it once for each key. Successful answers and the handler's own refusals
 * are remembered; failures that another attempt could change are not.
 */
final class Idempotency implements Step
{
    /** Client errors that a later attempt may not get again. */
    private const PASSING = [401, 403, 408, 425, 429];

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly ExceptionMapper $mapper,
        private readonly ProblemRenderer $renderer,
    ) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $mode = $exchange->endpoint->idempotency;
        $header = $exchange->request->headers->get('Idempotency-Key');

        if ($mode === IdempotencyMode::None || ($header === null && $mode === IdempotencyMode::Optional)) {
            return $next($exchange);
        }

        if ($header === null) {
            throw Problems::idempotencyKeyMissing();
        }

        $value = KeyHeader::parse($header) ?? throw Problems::validation([
            new Issue('/headers/Idempotency-Key', 'invalid_format', 'Send a key of 1 to 255 printable characters, quoted or without spaces.'),
        ]);

        $exchange->idempotencyKey = $value;
        $actor = $exchange->actor();
        $key = new IdempotencyKey(
            $exchange->tenant()->id,
            // An id that is not text must not become the same scope as another one.
            json_encode([$actor->kind->value, $actor->id, $actor->onBehalfOf], JSON_THROW_ON_ERROR),
            $exchange->endpoint->api,
            $exchange->endpoint->id,
            $value,
        );

        $thrown = null;
        $result = $this->store->execute($key, $this->fingerprint($exchange), function () use ($exchange, $next, &$thrown): IdempotentOutcome {
            try {
                return new IdempotentOutcome($this->stored($next($exchange)));
            } catch (HttpResponseException $exception) {
                // The caller gets this response, so its status decides, as for any other answer.
                $response = $exception->getResponse();
                $status = $response->getStatusCode();

                if ($status >= 400 && ! $this->lasting($exchange, $status)) {
                    throw $exception;
                }

                $thrown = $exception;

                return new IdempotentOutcome($this->storedResponse($response), keepChanges: $status < 400);
            } catch (Throwable $exception) {
                $problem = $this->mapper->map($exception);

                if (! $this->lasting($exchange, $problem->status)) {
                    throw $exception;
                }

                return new IdempotentOutcome(
                    $this->stored($this->renderer->render($problem, $exchange->api, $exchange->requestId)),
                    keepChanges: false,
                );
            }
        });

        // The first time the response goes out as it was thrown, cookies included.
        if ($thrown !== null && ! $result->replayed) {
            throw $thrown;
        }

        $headers = $result->answer->headers;

        if ($result->replayed) {
            $headers['Idempotency-Replayed'] = 'true';
        }

        return Answer::encoded($result->answer->status, $result->answer->body, $headers);
    }

    /** A refusal of the handler that another attempt would get again. */
    private function lasting(Exchange $exchange, int $status): bool
    {
        return $exchange->handlerStarted && $status >= 400 && $status < 500 && ! in_array($status, self::PASSING, true);
    }

    /** A streamed body cannot be read twice, so its repeat has none. */
    private function storedResponse(Response $response): StoredAnswer
    {
        $headers = [];

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $name = ucwords(strtolower((string) $name), '-');

            if ($name !== 'Date') {
                $headers[$name] = implode(', ', array_filter((array) $values, is_string(...)));
            }
        }

        $content = $response->getContent();

        return new StoredAnswer($response->getStatusCode(), $headers, $content === false ? null : $content);
    }

    private function fingerprint(Exchange $exchange): string
    {
        $wire = clone $exchange->wire();
        $headers = (array) $wire->headers;

        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'Idempotency-Key') === 0) {
                unset($headers[$name]);
            }
        }

        $wire->headers = (object) $headers;

        return Fingerprint::of([$exchange->mount(), $wire, $exchange->request->headers->get('If-Match')]);
    }

    private function stored(Answer $answer): StoredAnswer
    {
        return new StoredAnswer($answer->status, $answer->headers, $answer->content());
    }
}
