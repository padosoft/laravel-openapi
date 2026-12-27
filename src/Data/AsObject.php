<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use Attribute;

/**
 * The value is one of several types, and no array among them: if it is a PHP array, it is a JSON
 * object, also when it is empty.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class AsObject {}
