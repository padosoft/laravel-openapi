<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/** A parenthesised list of items with parameters of its own. */
final readonly class InnerList
{
    /**
     * @param  list<Item>  $items
     * @param  array<string, int|float|string|bool|Token|ByteSequence|Date|DisplayString>  $parameters
     */
    public function __construct(public array $items, public array $parameters = []) {}
}
