<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use DateTimeImmutable;
use Padosoft\OpenApi\Problems\Issue;
use RuntimeException;
use stdClass;

/**
 * The server answered with a problem. A generated client throws a subclass with typed details for
 * an error the endpoint declares, and `GenericApiError` for every other code.
 */
abstract class ApiError extends RuntimeException
{
    /** The `code` of the problem. PHP keeps `$code` of an exception for a number. */
    public readonly string $errorCode;

    public function __construct(
        public readonly string $endpointId,
        public readonly int $status,
        public readonly stdClass $problem,
        public readonly ?DateTimeImmutable $retryAfter = null,
    ) {
        $this->errorCode = is_string($problem->code ?? null) ? $problem->code : 'unknown';
        $message = $problem->detail ?? $problem->title ?? null;

        parent::__construct(is_string($message) ? $message : $this->errorCode, $status);
    }

    public function is(string $code): bool
    {
        return $this->errorCode === $code;
    }

    /** The `details` of the problem as they arrived, or null. */
    public function rawDetails(): mixed
    {
        return $this->problem->details ?? null;
    }

    /** @return list<Issue> What is wrong with the request, after a validation error. */
    public function issues(): array
    {
        $issues = [];

        foreach (is_array($this->problem->issues ?? null) ? $this->problem->issues : [] as $issue) {
            if ($issue instanceof stdClass && is_string($issue->pointer ?? null) && is_string($issue->code ?? null)) {
                $issues[] = new Issue($issue->pointer, $issue->code, is_string($issue->message ?? null) ? $issue->message : '');
            }
        }

        return $issues;
    }
}
