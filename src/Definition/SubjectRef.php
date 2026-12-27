<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** Which record an endpoint acts on: its kind and the path parameter that holds its id. */
final readonly class SubjectRef
{
    public function __construct(public string $kind, public string $parameter) {}
}
