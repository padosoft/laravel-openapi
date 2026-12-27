<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Testing;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Padosoft\OpenApi\Contracts\ActorResolver;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Definition\IdempotencyMode;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Calls an endpoint by its definition, the way a generated client would. It sends the request
 * through the application's HTTP kernel: `new ApiClient($this->app)`.
 */
final class ApiClient
{
    public function __construct(private readonly Container $container) {}

    public function actingAs(?Actor $actor): self
    {
        $this->container->instance(ActorResolver::class, new FakeActorResolver($actor));

        return $this;
    }

    /**
     * @param  class-string<EndpointDefinition>  $definition
     * @param  array<string, string|int>  $params  Path parameters, those of the mount point included.
     * @param  array<string, scalar|list<scalar>>  $query  A list repeats the name.
     * @param  mixed  $body  Encoded as JSON. Null sends no body.
     * @param  array<string, string>  $headers
     * @param  string|false|null  $idempotencyKey  Null makes a new key where the endpoint takes one; false sends none.
     * @return TestResponse<Response>
     */
    public function call(
        string $definition,
        array $params = [],
        array $query = [],
        mixed $body = null,
        array $headers = [],
        ?string $ifMatch = null,
        string|false|null $idempotencyKey = null,
    ): TestResponse {
        $endpoint = $definition::define();
        $uri = $this->uri($definition);

        foreach ($params as $name => $value) {
            $uri = str_replace('{'.$name.'}', rawurlencode((string) $value), $uri);
        }

        $pairs = [];

        foreach ($query as $name => $values) {
            foreach (is_array($values) ? $values : [$values] as $value) {
                $pairs[] = rawurlencode($name).'='.rawurlencode(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
            }
        }

        $headers += ['Accept' => 'application/json'];

        if ($body !== null) {
            $headers += ['Content-Type' => $endpoint->contentTypes[0] ?? 'application/json'];
        }

        if ($ifMatch !== null) {
            $headers['If-Match'] = $ifMatch;
        }

        if ($idempotencyKey !== false && $endpoint->idempotency !== IdempotencyMode::None) {
            $headers['Idempotency-Key'] = '"'.($idempotencyKey ?? (string) Str::uuid7()).'"';
        }

        $server = [];

        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
        }

        $request = Request::createFromBase(SymfonyRequest::create(
            $pairs === [] ? $uri : $uri.'?'.implode('&', $pairs),
            $endpoint->method,
            server: $server,
            content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        ));
        $kernel = $this->container->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    private function uri(string $definition): string
    {
        foreach ($this->container->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if (ApiRoutes::definitionOf($route) === $definition) {
                return '/'.ltrim($route->uri(), '/');
            }
        }

        throw new LogicException("$definition has no route.");
    }
}
