<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

/** A problem with one of the codes that every API has. Create it with `Problems`. */
final class BuiltInProblem extends ApiProblem
{
    /**
     * @param  list<Issue>  $issues
     * @param  array<string, mixed>|null  $details
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $code,
        int $status,
        string $title,
        ?string $detail = null,
        ?array $details = null,
        array $issues = [],
        array $headers = [],
    ) {
        parent::__construct($code, $status, $title, $detail, $details, $issues, null, $headers, true);
    }
}
