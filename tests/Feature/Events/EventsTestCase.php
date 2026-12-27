<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Padosoft\OpenApi\Events\EventsServiceProvider;
use Padosoft\OpenApi\Events\Security\Resolver;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Testing\FakeResolver;
use Padosoft\OpenApi\Events\Testing\Webhooks;
use Padosoft\OpenApi\Tests\Feature\Events\Support\Database;

/**
 * SQLite in memory by default. OPENAPI_TEST_DB=pgsql with OPENAPI_TEST_PGSQL_URL runs the
 * same tests on PostgreSQL. The database at that address is wiped.
 */
abstract class EventsTestCase extends TestCase
{
    protected HttpSigner $signer;

    /** @var array{signer: HttpSigner, jwks: string, privateKey: string} */
    protected array $key;

    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [EventsServiceProvider::class];
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $this->key = Webhooks::key('2026-12');
        $this->signer = $this->key['signer'];

        $config = $app->make(Repository::class);
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $config->set('cache.default', 'array');
        Database::configure($config, getenv('OPENAPI_TEST_DB') === 'pgsql');
        $config->set('openapi-events.source', 'urn:test:app');
        $config->set('openapi-events.signing.key_id', '2026-12');
        $config->set('openapi-events.signing.private_key', $this->key['privateKey']);
        $config->set('openapi-events.signing.jwks_path', '.well-known/jwks.json');
        $config->set('openapi-events.receiver.profiles.default', [
            'url' => 'http://localhost/hooks?b=2&a=1',
            'keys' => $this->key['jwks'],
            'allowed_sources' => ['urn:test:app'],
            'allowed_types' => ['com.example.thing.happened.v1'],
        ]);

        $app->instance(Resolver::class, new FakeResolver(['hooks.example.test' => ['93.184.216.34']]));
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Artisan::call('migrate');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}
