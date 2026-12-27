<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

use InvalidArgumentException;

/** Raised when a field value is not a valid Structured Field. The message never quotes the input. */
final class MalformedField extends InvalidArgumentException {}
