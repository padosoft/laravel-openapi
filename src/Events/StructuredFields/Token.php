<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/** An sf-token (RFC 9651 section 3.3.4). */
final readonly class Token
{
    public function __construct(public string $value) {}
}
