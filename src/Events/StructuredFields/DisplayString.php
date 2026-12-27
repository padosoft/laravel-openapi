<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/** An sf-displaystring (RFC 9651 section 3.3.8): UTF-8 text. */
final readonly class DisplayString
{
    public function __construct(public string $value) {}
}
