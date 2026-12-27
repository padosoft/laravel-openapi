<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** Implemented by the one generated class that describes a whole API. */
interface ApiDefinition
{
    public static function define(): Api;
}
