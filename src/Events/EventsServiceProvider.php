<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Padosoft\OpenApi\Events\Receiver\DatabaseInbox;
use Padosoft\OpenApi\Events\Receiver\Inbox;
use Padosoft\OpenApi\Events\Receiver\ReceiveWebhook;
use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\Resolver;
use Padosoft\OpenApi\Events\Security\SystemResolver;
use Padosoft\OpenApi\Events\Sender\DatabaseOutbox;
use Padosoft\OpenApi\Events\Sender\Endpoints;
use Padosoft\OpenApi\Events\Sender\Outbox;
use Padosoft\OpenApi\Events\Sender\Relay;
use Padosoft\OpenApi\Events\Sender\RelayCommand;
use Padosoft\OpenApi\Events\Sender\RetryPolicy;
use Padosoft\OpenApi\Events\Signature\Base64Url;
use Padosoft\OpenApi\Events\Signature\EventSigner;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Signature\PublicKeysController;
use Padosoft\OpenApi\Events\Transport\CurlTransport;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;
use Psr\Log\LoggerInterface;

final class EventsServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__.'/../../config/openapi-events.php';

    private const MIGRATIONS = __DIR__.'/../../database/migrations/events';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'openapi-events');

        $this->app->singleton(EventSchemas::class, function (Container $app): EventSchemas {
            $schemas = new EventSchemas;

            foreach ((array) $app->make(Repository::class)->get('openapi-events.schemas', []) as $type => $schema) {
                if (! is_string($schema) && ! is_array($schema)) {
                    throw new InvalidArgumentException("The schema for $type must be an array or a string.");
                }

                /** @var array<string, mixed>|string $schema */
                $schemas->register((string) $type, $schema);
            }

            return $schemas;
        });

        $this->app->scoped(EventContext::class);
        $this->app->bind(EventFactory::class, fn (Container $app): EventFactory => new EventFactory(
            $app->make(EventContext::class),
            $this->text($app, 'source'),
        ));

        $this->app->bind(Inbox::class, fn (Container $app): Inbox => new DatabaseInbox(
            $app->make(ConnectionResolverInterface::class),
            $this->text($app, 'database.connection'),
        ));
        $this->app->bind(Outbox::class, function (Container $app): Outbox {
            $branches = $app->make(Repository::class)->get('openapi.max_union_branches');

            return new DatabaseOutbox(
                $app->make(ConnectionResolverInterface::class),
                $app->make(EventSchemas::class),
                $this->text($app, 'database.connection'),
                is_int($branches) && $branches > 0 ? $branches : 1024,
            );
        });

        $this->app->bind(Resolver::class, SystemResolver::class);
        $this->app->bind(EndpointGuard::class, fn (Container $app): EndpointGuard => new EndpointGuard(
            $app->make(Resolver::class),
            $app->make(Repository::class)->get('openapi-events.sender.allow_local_targets_in_development') === true
                // Only where it is known to be a developer's machine or a test.
                && $this->app->environment('local', 'testing'),
        ));
        $this->app->bind(WebhookTransport::class, fn (Container $app): WebhookTransport => new CurlTransport(
            $this->number($app, 'sender.timeout_ms', 10_000),
            $this->number($app, 'sender.connect_timeout_ms', 5_000),
        ));

        $this->app->bind(EventSigner::class, function (Container $app): EventSigner {
            $keyId = $this->text($app, 'signing.key_id');
            $seed = Base64Url::decode($this->text($app, 'signing.private_key') ?? '');

            if ($keyId === null || $seed === null || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
                throw new InvalidArgumentException('Set openapi-events.signing.key_id and private_key to sign webhooks.');
            }

            return HttpSigner::ed25519($keyId, $seed);
        });

        $this->app->bind(Endpoints::class, fn (Container $app): Endpoints => new Endpoints(
            $app->make(ConnectionResolverInterface::class),
            $app->make(EndpointGuard::class),
            $app->make(Encrypter::class),
            $this->text($app, 'database.connection'),
        ));

        $this->app->bind(Relay::class, function (Container $app): Relay {
            $backoff = array_values(array_map(
                static fn (mixed $s): int => is_numeric($s) ? max(1, (int) $s) : 60,
                (array) $app->make(Repository::class)->get('openapi-events.sender.backoff'),
            ));

            return new Relay(
                $app->make(ConnectionResolverInterface::class),
                $app->make(EndpointGuard::class),
                $app->make(WebhookTransport::class),
                static fn (): EventSigner => $app->make(EventSigner::class),
                $app->make(Encrypter::class),
                new RetryPolicy(
                    $backoff === [] ? RetryPolicy::DEFAULT_BACKOFF : $backoff,
                    $this->number($app, 'sender.max_age', 259_200),
                    $this->number($app, 'sender.client_error_attempts', 4),
                    $this->number($app, 'sender.unauthorized_max_age', 86_400),
                ),
                $app->make(Dispatcher::class),
                $app->make(LoggerInterface::class),
                $this->text($app, 'database.connection'),
                $this->number($app, 'sender.lease', 120),
                $this->number($app, 'sender.response_limit', 4096),
                max(1, $this->number($app, 'sender.max_unfinished_claims', 5)),
            );
        });
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('openapi.webhook', ReceiveWebhook::class);

        if ($this->app->make(Repository::class)->get('openapi-events.database.migrations') !== false) {
            $this->loadMigrationsFrom(self::MIGRATIONS);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([RelayCommand::class, PruneCommand::class]);
            $this->publishes([self::CONFIG => $this->app->configPath('openapi-events.php')], 'openapi-events-config');
        }

        $path = $this->text($this->app, 'signing.jwks_path');

        if ($path !== null && ! $this->app->routesAreCached()) {
            $router->get($path, PublicKeysController::class);
        }
    }

    private function text(Container $app, string $key): ?string
    {
        $value = $app->make(Repository::class)->get("openapi-events.$key");

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function number(Container $app, string $key, int $default): int
    {
        $value = $app->make(Repository::class)->get("openapi-events.$key");

        return is_numeric($value) ? (int) $value : $default;
    }
}
