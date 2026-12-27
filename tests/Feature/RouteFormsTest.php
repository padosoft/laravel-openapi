<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Padosoft\OpenApi\Tests\Fixtures\Extra\Gate;
use Padosoft\OpenApi\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware that the application puts on the routes of an API runs for every spelling of a path that
 * reaches an endpoint. The paths are sent as written: the test helpers of Laravel would tidy them.
 */
final class RouteFormsTest extends TestCase
{
    /** @var list<string> Forms that must reach the route, so that the test cannot pass by matching nothing. */
    private const REACHING = ['/guarded/books/status', '/guarded/books/status/', '/guarded/books/status?x=1', '/guarded/books', '/guarded/books/', '/guarded/books/bok_1', '/guarded/books/bok_1/'];

    private const OTHER = [
        '//guarded/books/status', '///guarded/books/status', '/guarded//books/status', '/guarded/books//status', '/guarded/books/status//',
        '/%67uarded/books/status', '/%67%75arded/books/status', '/guarded/%62ooks/status', '/guarded/books/%73tatus',
        '/guarded%2Fbooks/status', '/guarded%2fbooks%2fstatus', '/guarded/books/status%2F', '/guarded/books/status%20', '/guarded/books/status%00',
        '/GUARDED/books/status', '/guarded/BOOKS/status', '/guarded/./books/status', '/guarded/books/../books/status', '/x/../guarded/books/status',
        '/guarded/books/status;a=1', '/guarded/books/status.json', '/index.php/guarded/books/status', '/guarded\\books\\status',
        '/guarded/books/bok%5F1', '/guarded/books/bok_1%2F', '/guarded/%2e/books', '//guarded/books', '/%67uarded/books/bok_1',
    ];

    protected function defineRoutes($router): void
    {
        $router->prefix('guarded')->middleware(Gate::class)->group(__DIR__.'/../Fixtures/Generated/routes/books.php');
    }

    public function test_no_form_of_a_path_gets_past_the_middleware(): void
    {
        $this->assertGuarded();
    }

    public function test_the_same_holds_with_cached_routes(): void
    {
        $router = $this->application()->make(Router::class);
        $routes = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);
        $compiled = $routes->compile();
        $router->setCompiledRoutes(['compiled' => $compiled['compiled'], 'attributes' => $compiled['attributes']]);
        $this->assertInstanceOf(CompiledRouteCollection::class, $router->getRoutes());

        $this->assertGuarded();
    }

    private function assertGuarded(): void
    {
        $this->book();
        $this->api();

        foreach ([...self::REACHING, ...self::OTHER] as $path) {
            foreach (['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'] as $method) {
                $status = $this->send($method, $path)->getStatusCode();

                $this->assertContains($status, [Gate::STATUS, 404, 405], "$method $path");

                if ($method === 'GET' && in_array($path, self::REACHING, true)) {
                    $this->assertSame(Gate::STATUS, $status, "$method $path");
                    $this->assertSame(Gate::STATUS, $this->send('HEAD', $path)->getStatusCode(), "HEAD $path");
                }
            }

            // Laravel answers OPTIONS itself, without the route: it must say no more than the methods.
            $options = $this->send('OPTIONS', $path);
            $this->assertContains($options->getStatusCode(), [200, 404, 405], "OPTIONS $path");

            if ($options->getStatusCode() === 200) {
                $this->assertSame('', (string) $options->getContent(), "OPTIONS $path");
            }
        }

        $this->assertSame([], $this->probe()->runs);
    }

    private function send(string $method, string $path): Response
    {
        // Built from server variables, as PHP does for a real request.
        $request = new Request(server: [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path,
            'QUERY_STRING' => (string) (explode('?', $path, 2)[1] ?? ''),
            'HTTP_HOST' => 'localhost',
            'HTTP_ACCEPT' => 'application/json',
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
        ]);

        return $this->application()->make(Kernel::class)->handle($request);
    }
}
