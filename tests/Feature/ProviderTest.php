<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use Padosoft\OpenApi\Events\EventsServiceProvider;
use Padosoft\OpenApi\OpenApiServiceProvider;
use Padosoft\OpenApi\Tests\TestCase;

final class ProviderTest extends TestCase
{
    public function test_the_package_provider_loads_the_events_provider(): void
    {
        $this->assertNotContains(EventsServiceProvider::class, $this->getPackageProviders($this->application()));
        $this->assertNotEmpty($this->application()->getProviders(EventsServiceProvider::class));
        $this->assertNotNull(config('openapi-events'));
        $this->assertNotEmpty(ServiceProvider::pathsToPublish(EventsServiceProvider::class));
    }

    public function test_composer_discovers_the_provider(): void
    {
        /** @var array{extra: array{laravel: array{providers: list<string>}}, require: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true);

        $this->assertSame([OpenApiServiceProvider::class], $composer['extra']['laravel']['providers']);
        $this->assertArrayHasKey('ext-curl', $composer['require']);
    }
}
