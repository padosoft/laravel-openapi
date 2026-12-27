<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\DeleteBook\DeleteBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksEndpoint;
use Padosoft\OpenApi\Tests\TestCase;
use RuntimeException;

final class ProblemsTest extends TestCase
{
    public function test_a_problem_always_has_a_detail(): void
    {
        $this->api();

        $this->raw('GET', '/v1/nothing')->assertNotFound()->assertJsonPath('detail', 'No such path')->assertJsonPath('title', 'No such path');
        $this->api(self::person(scopes: []))->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertForbidden()->assertJsonPath('detail', 'Missing scope: books:read.');
        $this->probe()->hook = fn () => throw Problems::conflict();
        $this->book();
        $conflict = $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertStatus(409);
        $this->assertSame($conflict->json('title'), $conflict->json('detail'));
    }

    public function test_a_500_reveals_nothing(): void
    {
        $this->book();
        $this->probe()->hook = fn () => throw new RuntimeException('password=hunter2 at C:/secret');

        $response = $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1']);

        $response->assertStatus(500)->assertJsonPath('code', 'internal_error')->assertJsonPath('type', 'https://library.example/errors/internal_error');
        $this->assertStringNotContainsString('hunter2', (string) $response->getContent());
        $this->assertStringNotContainsString('secret', (string) $response->getContent());
        $this->assertSame(['type', 'title', 'status', 'detail', 'instance', 'code'], array_keys((array) $response->json()));
        $this->assertSame('urn:uuid:'.$response->headers->get('X-Request-Id'), $response->json('instance'));
        $this->assertMatchesApi($response, GetBookEndpoint::class);
    }

    public function test_exceptions_of_laravel_become_problems(): void
    {
        $this->book();
        $this->api();

        foreach ([
            [new ModelNotFoundException('App\\Secret'), 404, 'not_found'],
            [new AuthenticationException, 401, 'unauthorized'],
            [Problems::rateLimited(7), 429, 'rate_limited'],
            [Problems::stepUpRequired(900), 401, 'step_up_required'],
            [Problems::unavailable(30), 503, 'unavailable'],
        ] as [$exception, $status, $code]) {
            $this->probe()->hook = fn () => throw $exception;

            $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertStatus($status)->assertJsonPath('code', $code);
        }
    }

    public function test_unknown_paths_and_methods_under_the_api(): void
    {
        $this->raw('GET', '/v1/nothing')->assertNotFound()->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'route_not_found')->assertJsonPath('type', 'https://library.example/errors/route_not_found');

        $response = $this->raw('PUT', '/v1/books/bok_1', '{}');
        $response->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');

        $allow = explode(', ', (string) $response->headers->get('Allow'));
        sort($allow);
        $this->assertSame(['DELETE', 'GET', 'HEAD', 'PATCH'], $allow);
    }

    public function test_failures_of_the_applications_middleware_on_api_routes(): void
    {
        $router = $this->application()->make(Router::class);
        $router->aliasMiddleware('deny', DenyingMiddleware::class);

        foreach ($router->getRoutes()->getRoutes() as $route) {
            if ($route->getName() === 'openapi.books.list') {
                $route->middleware('deny');
            }
        }

        $this->api()->call(ListBooksEndpoint::class)->assertStatus(401)->assertJsonPath('code', 'unauthorized');
    }

    public function test_routes_of_the_application_keep_laravels_behaviour(): void
    {
        config(['app.debug' => false]);

        $this->raw('GET', '/host/boom')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        $this->raw('GET', '/host/nothing')->assertNotFound()->assertHeader('Content-Type', 'application/json')->assertJsonMissingPath('code');
        $this->raw('GET', '/host/only-post')->assertStatus(405)->assertJsonMissingPath('code');
        $this->raw('GET', '/elsewhere')->assertNotFound()->assertJsonMissingPath('code');
    }

    public function test_head_and_delete_without_a_body(): void
    {
        $this->book();

        $this->api()->call(DeleteBookEndpoint::class, ['book_id' => 'bok_1'], ifMatch: '"r1"')
            ->assertNoContent()->assertHeaderMissing('Content-Type');
    }
}

final class DenyingMiddleware
{
    public function handle(Request $request, \Closure $next): never
    {
        throw new AuthenticationException;
    }
}
