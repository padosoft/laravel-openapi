<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use Attribute;

/** Name of the field on the wire when it differs from the property name. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class Wire
{
    public function __construct(public string $name) {}
}
