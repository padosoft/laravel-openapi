<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use ReflectionParameter;

/** @internal */
final class Fields
{
    public static function wireName(ReflectionParameter $parameter): string
    {
        $wire = $parameter->getAttributes(Wire::class);

        return $wire === [] ? $parameter->getName() : $wire[0]->newInstance()->name;
    }
}
