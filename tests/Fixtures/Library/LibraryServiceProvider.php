<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library;

use Illuminate\Support\ServiceProvider;

/** What an application writes to use the generated code, besides one class for each endpoint. */
final class LibraryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'openapi.handlers' => ['Padosoft\\OpenApi\\Tests\\Fixtures\\Generated' => __NAMESPACE__.'\\Http'],
            'openapi.subjects.book' => BookSubjects::class,
        ]);
        $this->app->singletonIf(Probe::class);
    }
}
