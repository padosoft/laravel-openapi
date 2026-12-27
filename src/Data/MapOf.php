<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use Attribute;

/**
 * The array is a JSON object with free keys and values of this type: a type name, or the shape of
 * values that are lists or objects themselves.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class MapOf
{
    public function __construct(public string|ListOf|MapOf|AsObject $type) {}
}
