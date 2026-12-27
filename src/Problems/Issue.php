<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

/** One invalid field. */
final readonly class Issue
{
    /** @param string $pointer JSON Pointer (RFC 6901) starting with /params, /query, /headers or /body. */
    public function __construct(public string $pointer, public string $code, public string $message) {}
}
