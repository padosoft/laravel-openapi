<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

use RuntimeException;

/**
 * A failure that is answered as Problem Details (RFC 9457). Its texts are sent to the caller,
 * so they must never hold internal information.
 */
abstract class ApiProblem extends RuntimeException
{
    /**
     * @param  list<Issue>  $issues
     * @param  object|array<string, mixed>|null  $details
     * @param  array<string, string>  $headers
     * @param  bool  $builtIn  Codes of this package follow the case style of the API.
     */
    public function __construct(
        public readonly string $problemCode,
        public readonly int $status,
        public readonly string $title,
        public readonly ?string $detail = null,
        public readonly object|array|null $details = null,
        public readonly array $issues = [],
        public readonly ?string $resolution = null,
        public readonly array $headers = [],
        public readonly bool $builtIn = false,
    ) {
        parent::__construct($detail ?? $title);
    }
}
