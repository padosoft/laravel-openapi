<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Finds the problem that stands for an exception. Messages of exceptions are never passed on. */
final class ExceptionMapper
{
    public function __construct(private readonly Repository $config) {}

    public function map(Throwable $exception): ApiProblem
    {
        return match (true) {
            $exception instanceof ApiProblem => $exception,
            $exception instanceof AuthenticationException => Problems::unauthorized($this->challenge()),
            $exception instanceof AuthorizationException => Problems::forbidden(),
            $exception instanceof ModelNotFoundException => Problems::notFound(),
            $exception instanceof ValidationException => Problems::validation($this->issues($exception)),
            $exception instanceof HttpExceptionInterface => $this->http($exception),
            default => Problems::internal(),
        };
    }

    public function challenge(): string
    {
        $challenge = $this->config->get('openapi.challenge');

        return is_string($challenge) ? $challenge : 'Bearer';
    }

    private function http(HttpExceptionInterface $exception): ApiProblem
    {
        $headers = [];

        foreach ($exception->getHeaders() as $name => $value) {
            if (is_string($value) || is_int($value)) {
                $headers[(string) $name] = (string) $value;
            }
        }

        $retryAfter = (int) ($headers['Retry-After'] ?? 60);

        return match ($status = $exception->getStatusCode()) {
            400 => Problems::badRequest(),
            401 => Problems::unauthorized($headers['WWW-Authenticate'] ?? $this->challenge()),
            403 => Problems::forbidden(),
            404 => Problems::notFound(),
            405 => Problems::methodNotAllowed($headers),
            409 => Problems::conflict(),
            413 => Problems::payloadTooLarge(),
            415 => Problems::unsupportedMediaType(),
            429 => Problems::rateLimited($retryAfter, $headers),
            503 => Problems::unavailable($retryAfter),
            default => $status >= 400 && $status < 500 ? Problems::httpError($status) : Problems::internal(),
        };
    }

    /** @return list<Issue> */
    private function issues(ValidationException $exception): array
    {
        $issues = [];

        foreach ($exception->errors() as $field => $messages) {
            $pointer = '/body/'.str_replace('.', '/', str_replace(['~', '/'], ['~0', '~1'], (string) $field));

            foreach (is_array($messages) ? $messages : [$messages] as $message) {
                $issues[] = new Issue($pointer, 'invalid', is_string($message) ? $message : 'The value is not accepted.');
            }
        }

        return $issues;
    }
}
