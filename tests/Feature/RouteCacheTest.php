<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\TestCase;

/** The same requests with the routes compiled, as `route:cache` does in production. */
final class RouteCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $router = $this->application()->make('router');
        $routes = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);

        foreach ($routes->getRoutes() as $route) {
            $route->prepareForSerialization();
        }

        // What the cache file holds: plain data only.
        $restored = eval('return '.var_export($routes->compile(), true).';');
        $this->assertIsArray($restored);
        $router->setCompiledRoutes($restored);
    }

    protected function defineRoutes($router): void
    {
        $router->prefix('v1')->group(__DIR__.'/../Fixtures/Generated/routes/books.php');
    }

    public function test_cached_routes_serve_the_api(): void
    {
        $this->book();

        $this->assertInstanceOf(CompiledRouteCollection::class, $this->application()->make('router')->getRoutes());
        $this->api()->call(CreateBookEndpoint::class, body: self::newBook())->assertCreated();
        $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertOk();
        $this->raw('GET', '/v1/nothing')->assertNotFound()->assertJsonPath('code', 'route_not_found');
        $this->raw('PUT', '/v1/books/bok_1', '{}')->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');
        Artisan::call('openapi:check');
        $this->assertStringContainsString('proposal_gateway_not_bound', Artisan::output());
    }
}
