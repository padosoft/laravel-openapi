<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/** A bare item with its parameters. A float is an sf-decimal, an int an sf-integer. */
final readonly class Item
{
    /** @param array<string, int|float|string|bool|Token|ByteSequence|Date|DisplayString> $parameters */
    public function __construct(
        public int|float|string|bool|Token|ByteSequence|Date|DisplayString $value,
        public array $parameters = [],
    ) {}
}
