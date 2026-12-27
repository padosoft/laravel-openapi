<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Console;

use Illuminate\Routing\Router;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Routing\ApiRoutes;

/** Reads the API routes of the application. */
final class ApiInspector
{
    public function __construct(private readonly Router $router) {}

    /** @return list<array{definition: class-string<EndpointDefinition>, endpoint: Endpoint, uri: string}> */
    public function routes(): array
    {
        $routes = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $definition = ApiRoutes::definitionOf($route);

            if ($definition !== null) {
                $routes[] = ['definition' => $definition, 'endpoint' => $definition::define(), 'uri' => '/'.ltrim($route->uri(), '/')];
            }
        }

        return $routes;
    }
}
