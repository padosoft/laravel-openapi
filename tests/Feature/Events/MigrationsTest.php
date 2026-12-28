<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Padosoft\OpenApi\Events\EventsServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

final class MigrationsTest extends TestCase
{
    /** @param Application $app */
    protected function getPackageProviders($app): array
    {
        return [EventsServiceProvider::class];
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $config = $app->make(Repository::class);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        if ($this->dataName() === 'switched off') {
            // As an application writes it: without the other keys.
            $config->set('openapi-events.database', ['migrations' => false]);
        }
    }

    #[DataProvider('switches')]
    public function test_the_tables_are_created_unless_switched_off(bool $created): void
    {
        Artisan::call('migrate');

        foreach (['openapi_webhook_endpoints', 'openapi_webhook_deliveries', 'openapi_webhook_attempts'] as $table) {
            $this->assertSame($created, Schema::hasTable($table), $table);
        }
    }

    /** @return array<string, array{bool}> */
    public static function switches(): array
    {
        return ['by default' => [true], 'switched off' => [false]];
    }
}
