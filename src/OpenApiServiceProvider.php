<?php

declare(strict_types=1);

namespace Padosoft\OpenApi;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Padosoft\OpenApi\Console\CheckCommand;
use Padosoft\OpenApi\Console\PruneCommand;
use Padosoft\OpenApi\Console\RoutesCommand;
use Padosoft\OpenApi\Contracts\ActionPolicy;
use Padosoft\OpenApi\Contracts\ActorResolver;
use Padosoft\OpenApi\Contracts\IdempotencyStore;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Events\EventsServiceProvider;
use Padosoft\OpenApi\Idempotency\DatabaseIdempotencyStore;
use Padosoft\OpenApi\Identity\DenyAllActorResolver;
use Padosoft\OpenApi\Identity\SingleTenantResolver;
use Padosoft\OpenApi\Pagination\CursorCodec;
use Padosoft\OpenApi\Policy\DefaultActionPolicy;
use Padosoft\OpenApi\Problems\ApiExceptionRenderer;
use Padosoft\OpenApi\Validation\ComplexityGuard;
use Padosoft\OpenApi\Validation\SchemaStore;
use Throwable;

final class OpenApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/openapi.php', 'openapi');

        // Holds only parsed schema files, never anything about a request.
        $this->app->singletonIf(SchemaStore::class);
        $this->app->singletonIf(ComplexityGuard::class);

        $this->app->bindIf(ActorResolver::class, DenyAllActorResolver::class);
        $this->app->bindIf(TenantResolver::class, SingleTenantResolver::class);
        $this->app->bindIf(ActionPolicy::class, DefaultActionPolicy::class);

        $this->app->bindIf(DatabaseIdempotencyStore::class, function (Application $app): DatabaseIdempotencyStore {
            $config = $app->make(Repository::class);
            $connection = $config->get('openapi.idempotency.connection');
            $table = $config->get('openapi.idempotency.table');
            $ttl = $config->get('openapi.idempotency.ttl');

            return new DatabaseIdempotencyStore(
                $app->make('db'),
                is_string($connection) ? $connection : null,
                is_string($table) ? $table : 'openapi_idempotency_keys',
                is_numeric($ttl) ? (int) $ttl : 86_400,
            );
        });
        $this->app->bindIf(IdempotencyStore::class, DatabaseIdempotencyStore::class);

        $this->app->bindIf(CursorCodec::class, function (Application $app): CursorCodec {
            $config = $app->make(Repository::class);
            $key = $config->get('openapi.cursor_key');
            $candidates = is_string($key) && $key !== ''
                ? [$key]
                : [$config->get('app.key'), ...(array) $config->get('app.previous_keys', [])];
            $keys = array_values(array_filter($candidates, fn (mixed $value): bool => is_string($value) && $value !== ''));

            if ($keys === []) {
                throw new LogicException('Set APP_KEY or openapi.cursor_key: cursors are signed.');
            }

            /** @var list<string> $keys */
            return new CursorCodec($keys);
        });

        // Events and webhooks: their service provider is registered here.
        $this->app->register(EventsServiceProvider::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/openapi.php' => $this->app->configPath('openapi.php')], 'openapi-config');
            $migration = '2026_01_01_000000_create_openapi_idempotency_keys_table.php';
            $this->publishes([__DIR__.'/../database/migrations/'.$migration => $this->app->databasePath('migrations/'.$migration)], 'openapi-migrations');

            if ($this->app->make(Repository::class)->get('openapi.idempotency.migrations') !== false) {
                $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
            }

            $this->commands([CheckCommand::class, RoutesCommand::class, PruneCommand::class]);
        }

        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (! method_exists($handler, 'renderable')) {
                return;
            }

            $handler->renderable(fn (Throwable $exception, Request $request): ?Response => $this->app
                ->make(ApiExceptionRenderer::class)
                ->render($exception, $request));
        });
    }
}
