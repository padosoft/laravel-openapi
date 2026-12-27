<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use LogicException;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use ReflectionClass;

/** An endpoint of the sample with something changed, for what the sample does not declare. */
final class VariantEndpoint implements EndpointDefinition
{
    private static ?Endpoint $endpoint = null;

    /**
     * @param  class-string<EndpointDefinition>  $of
     * @param  array<string, mixed>  $changes
     */
    public static function change(string $of, array $changes): void
    {
        $values = $changes + get_object_vars($of::define());

        // The keys are the names of the constructor's parameters.
        self::$endpoint = (new ReflectionClass(Endpoint::class))->newInstanceArgs($values);
    }

    public static function define(): Endpoint
    {
        return self::$endpoint ?? throw new LogicException('Call change() first.');
    }
}
