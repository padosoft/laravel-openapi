<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use stdClass;

/** The request after validation, in wire names and converted types. */
final readonly class ValidatedRequest
{
    /** @param stdClass $wire Object with `params`, `query`, `headers` and, when sent, `body`. */
    public function __construct(public stdClass $wire) {}
}
