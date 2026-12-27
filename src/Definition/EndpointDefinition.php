<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** Implemented by the generated metadata class of one endpoint. */
interface EndpointDefinition
{
    public static function define(): Endpoint;
}
