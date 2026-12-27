<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase as Testbench;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\OpenApiServiceProvider;
use Padosoft\OpenApi\Testing\ApiClient;
use Padosoft\OpenApi\Testing\AssertsApi;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Author;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Book;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\BookStatus;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\LibraryServiceProvider;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sample library API mounted under /v1. It runs on SQLite in memory, or on PostgreSQL when
 * OPENAPI_TEST_DB=pgsql and OPENAPI_TEST_PGSQL_URL are set.
 */
abstract class TestCase extends Testbench
{
    use AssertsApi;

    public const SCOPES = ['books:read', 'books:write', 'books:delete', 'loans:write'];

    protected function getPackageProviders($app): array
    {
        return [OpenApiServiceProvider::class, LibraryServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app->make(Repository::class);
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $config->set('app.debug', true);
        $config->set('database.default', 'testing');

        if (getenv('OPENAPI_TEST_DB') === 'pgsql') {
            $config->set('database.connections.testing', self::postgres());
        } else {
            $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        }
    }

    /** @return array<string, mixed> */
    public static function postgres(): array
    {
        $url = parse_url((string) getenv('OPENAPI_TEST_PGSQL_URL'));

        if (! isset($url['host'], $url['port'], $url['user'], $url['pass'], $url['path'])) {
            throw new InvalidArgumentException('OPENAPI_TEST_PGSQL_URL must be pgsql://user:password@host:port/database');
        }

        return [
            'driver' => 'pgsql', 'host' => $url['host'], 'port' => $url['port'], 'database' => ltrim($url['path'], '/'),
            'username' => $url['user'], 'password' => $url['pass'], 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable',
        ];
    }

    protected function defineDatabaseMigrations(): void
    {
        $migrator = $this->application()->make('migrator');
        $migrator->path(__DIR__.'/Fixtures/Library/migrations');
        Artisan::call('migrate:fresh');
    }

    protected function defineRoutes($router): void
    {
        $router->prefix('v1')->group(__DIR__.'/Fixtures/Generated/routes/books.php');

        // Routes of the application itself, which the package must leave alone.
        $router->get('host/boom', fn () => throw new \RuntimeException('host secret'));
        $router->post('host/only-post', fn () => 'ok');
    }

    protected function api(?Actor $actor = null): ApiClient
    {
        return (new ApiClient($this->application()))->actingAs($actor ?? self::person());
    }

    protected function application(): Application
    {
        return $this->app ?? throw new InvalidArgumentException('No application.');
    }

    protected function probe(): Probe
    {
        return $this->application()->make(Probe::class);
    }

    /** @param list<string> $scopes */
    public static function person(array $scopes = self::SCOPES, string $id = 'usr_1'): Actor
    {
        return new Actor($id, ActorKind::Person, $scopes);
    }

    /** @param list<string> $scopes */
    public static function agent(array $scopes = self::SCOPES): Actor
    {
        return new Actor('agt_1', ActorKind::Agent, $scopes, onBehalfOf: 'usr_1');
    }

    protected function book(string $id = 'bok_1', string $title = 'Il nome della rosa', int $revision = 1, ?string $subtitle = null): Book
    {
        $book = new Book($id, $title, $subtitle, '9780306406157', [new Author('Umberto Eco', 1932)], ['novel'], BookStatus::from('available'), '1980-09-01', [], $revision);
        $this->application()->make(Books::class)->insert($book);

        return $book;
    }

    /** @return array<string, mixed> */
    protected static function newBook(): array
    {
        return ['title' => 'Baudolino', 'isbn' => '9780306406157', 'authors' => [['name' => 'Umberto Eco', 'born' => 1932]]];
    }

    /** @return TestResponse<Response> */
    protected function raw(string $method, string $uri, ?string $content = null, ?string $contentType = 'application/json'): TestResponse
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];

        if ($contentType !== null) {
            $server['CONTENT_TYPE'] = $contentType;
        }

        return $this->call($method, $uri, [], [], [], $server, $content);
    }

    /**
     * The pointers and codes of the issues, for comparing as a whole.
     *
     * @param  TestResponse<*>  $response
     * @return array<string, string>
     */
    protected function issues(TestResponse $response): array
    {
        $result = [];

        foreach ((array) $response->json('issues') as $issue) {
            if (is_array($issue) && is_string($issue['pointer'] ?? null) && is_string($issue['code'] ?? null)) {
                $result[$issue['pointer']] = $issue['code'];
            }
        }

        ksort($result);

        return $result;
    }
}
