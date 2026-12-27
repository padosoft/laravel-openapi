<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Router;
use Padosoft\OpenApi\Contracts\ActorResolver;
use Padosoft\OpenApi\Contracts\IdempotencyStore;
use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Contracts\SubjectResolver;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\Effect;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\IdempotencyMode;
use Padosoft\OpenApi\Events\Receiver\ReceiveWebhook;
use Padosoft\OpenApi\Idempotency\DatabaseIdempotencyStore;
use Padosoft\OpenApi\Identity\DenyAllActorResolver;
use Padosoft\OpenApi\Identity\SingleTenantResolver;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Routing\HandlerLocator;
use Padosoft\OpenApi\Validation\SchemaStore;
use PDOException;
use stdClass;
use Throwable;

/** Finds what would only fail at the first request. */
final class ApiChecker
{
    /** @var list<Finding> */
    private array $findings = [];

    public function __construct(
        private readonly ApiInspector $inspector,
        private readonly Container $container,
        private readonly Repository $config,
        private readonly SchemaStore $schemas,
        private readonly HandlerLocator $handlers,
    ) {}

    /** @return list<Finding> */
    public function check(): array
    {
        $this->findings = [];
        $routed = [];
        $apis = [];
        $signIn = false;
        $keys = false;

        foreach ($this->inspector->routes() as ['definition' => $definition, 'endpoint' => $endpoint]) {
            $signIn = $signIn || $endpoint->access === Access::SignedIn;
            $routed[$definition] = true;
            $apis[$endpoint->api] = true;
            $keys = $keys || $endpoint->idempotency !== IdempotencyMode::None;
        }

        if ($apis === []) {
            $this->error('no_api_routes', '-', 'No route of an API is registered.', 'Require the generated route files inside a route group.');

            return $this->findings;
        }

        if ($signIn && $this->container->make(ActorResolver::class) instanceof DenyAllActorResolver) {
            $this->error('actor_resolver_not_bound', '-', 'No ActorResolver is bound, so every request gets 401.', 'Bind '.ActorResolver::class.' in a service provider.');
        }

        if ($signIn && $this->config->get('openapi.single_tenant') !== true && $this->container->make(TenantResolver::class) instanceof SingleTenantResolver) {
            $this->warning('tenant_resolver_default', '-', 'Every caller is in the same tenant.', 'Bind '.TenantResolver::class.', or set openapi.single_tenant to true if the application has no tenants.');
        }

        if ($keys && $this->container->make(IdempotencyStore::class) instanceof DatabaseIdempotencyStore) {
            $this->scheduled('openapi:prune', 'idempotency_prune_not_scheduled', 'Old idempotency keys are never deleted.', 'daily');
        }

        $this->events();

        foreach (array_keys($apis) as $class) {
            $api = ApiRoutes::api($class);

            if (! in_array($api->modelVersion, Api::SUPPORTED_MODEL_VERSIONS, true)) {
                $this->error('model_version', '-', "The API uses model version {$api->modelVersion}.", $api->modelVersion > max(Api::SUPPORTED_MODEL_VERSIONS)
                    ? 'Update padosoft/laravel-openapi.'
                    : 'Update @padosoft/openapi and generate again.');
            }

            foreach ($api->endpoints as $definition) {
                $endpoint = $definition::define();

                if (! isset($routed[$definition])) {
                    $this->error('not_routed', $endpoint->id, 'The endpoint has no route.', 'Require its generated route file.');
                }

                $violations = $endpoint->accessViolations();

                if ($violations !== []) {
                    $this->error('public_access_conflict', $endpoint->id, 'The endpoint is public and declares '.implode(', ', $violations).'.', 'Drop them, or require sign-in.');
                }

                $this->handler($endpoint);
                $this->schemas($api, $endpoint);
                $this->subject($endpoint);

                if ($endpoint->agent->expose && $endpoint->effect() === Effect::Write && ! $this->container->bound(ProposalGateway::class)) {
                    $this->warning('proposal_gateway_not_bound', $endpoint->id, 'An agent write that needs a person would be refused.', 'Bind '.ProposalGateway::class.'.');
                }
            }
        }

        return $this->findings;
    }

    /** Warns about the scheduled commands of the events, when the application sends or receives any. */
    private function events(): void
    {
        if (! $this->config->has('openapi-events')) {
            return;
        }

        $sends = $this->sendsWebhooks();

        if ($sends) {
            $this->scheduled('openapi-events:relay', 'webhook_relay_not_scheduled', 'Webhooks are stored and never sent.', 'everyMinute');
        }

        if ($sends || $this->receivesWebhooks()) {
            $this->scheduled('openapi-events:prune', 'events_prune_not_scheduled', 'Old events and deliveries are never deleted.', 'daily');
        }
    }

    private function sendsWebhooks(): bool
    {
        $connection = $this->config->get('openapi-events.database.connection');

        try {
            $database = $this->container->make(ConnectionResolverInterface::class)->connection(is_string($connection) ? $connection : null);

            return $database->getSchemaBuilder()->hasTable('openapi_webhook_endpoints')
                && $database->table('openapi_webhook_endpoints')->where('active', true)->exists();
        } catch (QueryException|PDOException) {
            // Without the database, a signing key is the next best sign.
            return (bool) $this->config->get('openapi-events.signing.private_key');
        }
    }

    private function receivesWebhooks(): bool
    {
        if ((array) $this->config->get('openapi-events.receiver.handlers') !== []) {
            return true;
        }

        foreach ($this->container->make(Router::class)->getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && (str_starts_with($middleware, 'openapi.webhook') || str_starts_with($middleware, ReceiveWebhook::class))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function scheduled(string $command, string $code, string $message, string $every): void
    {
        foreach ($this->container->make(Schedule::class)->events() as $event) {
            if (preg_match('/(?<![\w:-])'.preg_quote($command, '/').'(?![\w:-])/', (string) $event->command) === 1) {
                return;
            }
        }

        $this->warning($code, '-', $message, "Schedule::command('$command')->$every();");
    }

    private function handler(Endpoint $endpoint): void
    {
        $interface = $endpoint->handler;

        if (! interface_exists($interface)) {
            $this->error('handler_missing', $endpoint->id, "The interface $interface does not exist.", 'Generate the code again.');

            return;
        }

        foreach (['handle', ...array_values($endpoint->serverRules)] as $method) {
            if (! method_exists($interface, $method)) {
                $this->error('rule_not_implemented', $endpoint->id, "$interface has no method $method.", 'Generate the code again.');
            }
        }

        $expected = $this->handlers->classFor($interface);

        if (! $this->handlers->exists($interface)) {
            $this->error('handler_not_found', $endpoint->id, $expected === null
                ? "No handler for $interface: its namespace is not in openapi.handlers."
                : "Expected the class $expected, which implements $interface.", $expected === null
                ? 'Map the namespace of the generated code to the namespace of your handlers in openapi.handlers.'
                : 'Write the class, or bind another one to the interface.');

            return;
        }

        try {
            $handler = $this->handlers->make($interface);
        } catch (Throwable $exception) {
            $this->error('handler_unresolvable', $endpoint->id, "The handler cannot be built: {$exception->getMessage()}", 'Fix the class or its dependencies.');

            return;
        }

        if (! $handler instanceof $interface) {
            $this->error('handler_wrong_type', $endpoint->id, (is_object($handler) ? $handler::class : 'What is bound')." does not implement $interface.", 'Add `implements` to the class.');
        }
    }

    private function subject(Endpoint $endpoint): void
    {
        $kind = $endpoint->subject?->kind;

        if ($kind === null) {
            if ($endpoint->ifMatch) {
                $this->error('if_match_without_subject', $endpoint->id, 'If-Match needs a record to compare with.', 'Declare the subject of the endpoint.');
            }

            return;
        }

        $resolver = $this->config->get("openapi.subjects.$kind");

        if (! is_string($resolver) || ! is_subclass_of($resolver, SubjectResolver::class)) {
            $this->error('subject_resolver_missing', $endpoint->id, "No SubjectResolver for $kind.", "Add openapi.subjects.$kind to the configuration.");
        }
    }

    private function schemas(Api $api, Endpoint $endpoint): void
    {
        $request = array_filter([
            'params' => $endpoint->paramsSchema,
            'query' => $endpoint->querySchema,
            'headers' => $endpoint->headersSchema,
            'body' => $endpoint->bodySchema,
        ]);
        $files = [...array_values($request), ...array_values(array_filter($endpoint->responses)), ...array_filter([$endpoint->proposalSchema])];

        foreach ($files as $file) {
            try {
                // Validating anything makes the file and all it refers to be read and parsed.
                $this->schemas->validate($api, $file, new stdClass);
                $this->walk($api, $this->schemas->document($api, $file), $file, $endpoint->id, in_array($file, $request, true) && $file !== $endpoint->headersSchema, []);
            } catch (Throwable $exception) {
                $this->error('invalid_schema', $endpoint->id, "$file: {$exception->getMessage()}", 'Generate the code again.');
            }
        }

        preg_match_all('~\{(/[^{}]*)\}~', (string) $endpoint->agent->describe, $matches);

        foreach ($matches[1] as $pointer) {
            [$part, $field] = explode('/', substr($pointer, 1), 2) + [1 => ''];
            $first = explode('/', $field)[0];

            if (! isset($request[$part]) || ! isset($this->schemas->document($api, $request[$part])->properties->{$first})) {
                $this->error('describe_pointer', $endpoint->id, "describe points at $pointer, which is not in the input.", 'Fix the sentence in the definition.');
            }
        }
    }

    /**
     * Follows every reference, and checks that request objects refuse unknown fields.
     *
     * @param  array<string, true>  $seen
     */
    private function walk(Api $api, mixed $node, string $file, string $endpoint, bool $closed, array $seen): void
    {
        if (is_array($node)) {
            foreach ($node as $child) {
                $this->walk($api, $child, $file, $endpoint, $closed, $seen);
            }
        }

        if (! $node instanceof stdClass) {
            return;
        }

        if ($closed && isset($node->properties) && ! property_exists($node, 'additionalProperties') && ! property_exists($node, 'unevaluatedProperties')) {
            $this->error('open_request_object', $endpoint, "$file has a request object that accepts unknown fields.", 'Generate with `additionalProperties: false`.');
        }

        $reference = $node->{'$ref'} ?? null;

        if (is_string($reference) && ! isset($seen["$file $reference"])) {
            $seen["$file $reference"] = true;
            [$target, $targetFile] = $this->schemas->reference($api, $reference, $file);
            $this->walk($api, $target, $targetFile, $endpoint, $closed, $seen);
        }

        foreach (get_object_vars($node) as $child) {
            $this->walk($api, $child, $file, $endpoint, $closed, $seen);
        }
    }

    private function error(string $code, string $endpoint, string $message, string $fix): void
    {
        $this->findings[] = new Finding($code, 'error', $endpoint, $message, $fix);
    }

    private function warning(string $code, string $endpoint, string $message, string $fix): void
    {
        $this->findings[] = new Finding($code, 'warning', $endpoint, $message, $fix);
    }
}
