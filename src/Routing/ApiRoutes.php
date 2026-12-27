<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Routing;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use InvalidArgumentException;
use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\ApiDefinition;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Http\EndpointController;

/**
 * Registers endpoints as Laravel routes. The generated route files call `add`; the application
 * loads them inside a group that sets the prefix and its own middleware.
 */
final class ApiRoutes
{
    /** Route action key that marks a route of an API. It is kept by route caching. */
    public const ACTION = 'openapi';

    /** @param class-string<EndpointDefinition> $definition */
    public static function add(string $definition): Route
    {
        $endpoint = $definition::define();
        $route = Router::match([$endpoint->method], $endpoint->path, EndpointController::class)
            ->name('openapi.'.$endpoint->id);
        $route->action[self::ACTION] = $definition;

        return $route;
    }

    /** @return class-string<EndpointDefinition>|null */
    public static function definitionOf(Route $route): ?string
    {
        $class = $route->getAction(self::ACTION);

        return is_string($class) && is_subclass_of($class, EndpointDefinition::class) ? $class : null;
    }

    public static function endpointOf(Route $route): ?Endpoint
    {
        $class = self::definitionOf($route);

        return $class === null ? null : $class::define();
    }

    public static function apiOf(Route $route): ?Api
    {
        $endpoint = self::endpointOf($route);

        return $endpoint === null ? null : self::api($endpoint->api);
    }

    public static function api(string $class): Api
    {
        if (! is_subclass_of($class, ApiDefinition::class)) {
            throw new InvalidArgumentException("$class does not implement ".ApiDefinition::class);
        }

        return $class::define();
    }
}
