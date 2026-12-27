<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use Attribute;

/**
 * The array is a JSON array of this type: a scalar type name, `mixed`, a class, or the shape of
 * items that are lists or objects themselves.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class ListOf
{
    public function __construct(public string|ListOf|MapOf|AsObject $type) {}
}
