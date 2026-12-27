<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventContext;
use Padosoft\OpenApi\Events\EventReader;
use Padosoft\OpenApi\Events\EventSchemas;
use Padosoft\OpenApi\Events\InvalidEvent;
use Padosoft\OpenApi\Events\Signature\Rejection;
use Padosoft\OpenApi\Events\Signature\SignatureRejected;
use Padosoft\OpenApi\Events\Signature\SignedRequest;
use Padosoft\OpenApi\Events\UnknownFields;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The webhook endpoint, as a middleware that answers by itself: the route behind it never runs.
 *
 * In order: size (413), method (405), signature (401), media type (415), content (422), then for each event one transaction that
 * records the id and runs the handler. A duplicate is answered like a success, with 204.
 */
final readonly class ReceiveWebhook
{
    public function __construct(
        private Container $container,
        private Repository $config,
        private SenderProfiles $profiles,
        private EventSchemas $schemas,
        private Inbox $inbox,
        private EventContext $context,
        private ConnectionResolverInterface $database,
        private Dispatcher $dispatcher,
        private LoggerInterface $log,
        private ExceptionHandler $exceptions,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $profile = 'default'): Response
    {
        $maxBytes = $this->integer('max_bytes', 1_048_576);

        // Before anything else. The declared length is looked at first, so that the body of
        // an honest but oversized request is not even read.
        if ((int) $request->headers->get('content-length') > $maxBytes || strlen($body = $request->getContent()) > $maxBytes) {
            $this->log->warning('Webhook body over the size limit.', ['reason' => Rejection::TooLarge->value, 'profile' => $profile]);

            return $this->problem(413, 'Content Too Large');
        }

        if (! $request->isMethod('POST')) {
            return $this->problem(405, 'Method Not Allowed', headers: ['Allow' => 'POST']);
        }

        $sender = $this->profiles->get($profile);
        $headers = [];

        // All of them: a signature may cover any, and another scheme keeps its own.
        foreach (array_keys($request->headers->all()) as $name) {
            $values = array_values(array_filter($request->headers->all((string) $name), is_string(...)));

            if ($values !== []) {
                $headers[(string) $name] = $values;
            }
        }

        if (($rejected = $this->verify($sender, $request->getMethod(), $headers, $body)) !== null) {
            $this->log->warning('Webhook signature rejected.', [
                'reason' => $rejected->reason->value,
                'profile' => $profile,
                'keyid' => $rejected->keyId === null ? null : substr($rejected->keyId, 0, 64),
            ]);

            // The same for every reason. RFC 9110 section 15.5.2 asks for a challenge.
            return $this->problem(401, 'Unauthorized', headers: ['WWW-Authenticate' => 'Signature']);
        }

        $media = strtolower(trim(explode(';', (string) $request->headers->get('content-type'))[0]));

        if ($media !== CloudEvent::MEDIA_TYPE && $media !== CloudEvent::BATCH_MEDIA_TYPE) {
            return $this->problem(415, 'Unsupported Media Type');
        }

        try {
            $events = $this->events($media === CloudEvent::BATCH_MEDIA_TYPE, $body, $sender);
        } catch (InvalidEvent $invalid) {
            $this->log->warning('Webhook body rejected.', ['profile' => $profile, 'issues' => array_slice($invalid->issues, 0, 20)]);

            return $this->problem(422, 'Unprocessable Content', array_slice($invalid->issues, 0, 20));
        }

        try {
            foreach ($events as $event) {
                $this->process($profile, $event);
            }
        } catch (Throwable $failure) {
            // Always 500, so the sender keeps trying: rendered as a 404 or a 422 by the
            // application, a passing failure would look like a wrong setup.
            $this->exceptions->report($failure);

            return $this->problem(500, 'Internal Server Error');
        }

        return new \Illuminate\Http\Response('', 204);
    }

    /**
     * Against our configured addresses only: the scheme, host and path of the request are the
     * caller's choice, and would let a delivery made for another receiver pass here.
     *
     * @param  array<string, list<string>>  $headers
     */
    private function verify(SenderProfile $sender, string $method, array $headers, string $body): ?SignatureRejected
    {
        $failure = null;

        foreach ($sender->urls as $url) {
            try {
                $sender->verifier->verify(new SignedRequest($method, $url, $headers, $body));

                return null;
            } catch (SignatureRejected $rejected) {
                $failure = $rejected;
            }
        }

        return $failure;
    }

    /**
     * Every event is checked before any is processed.
     *
     * @return list<CloudEvent>
     */
    private function events(bool $batch, string $body, SenderProfile $sender): array
    {
        // The same two limits as for request bodies, before anything walks the data.
        $depth = $this->limit('max_body_depth', 64);
        $branches = $this->limit('max_union_branches', 1024);
        $events = $batch
            ? EventReader::batch($body, $this->integer('max_batch', 100), $depth)
            : [EventReader::single($body, $depth)];

        $checked = [];
        $issues = [];

        foreach ($events as $index => $event) {
            $prefix = count($events) > 1 ? "$index." : '';

            if ($event->hopCount > $this->integer('max_hops', 8)) {
                $this->log->alert('Webhook event over the hop limit: a loop between systems is likely.', [
                    'source' => $event->source, 'id' => $event->id, 'type' => $event->type, 'hopcount' => $event->hopCount,
                ]);
                $this->dispatcher->dispatch(new HopLimitExceeded($event));
                $issues[] = ['path' => $prefix.'hopcount', 'rule' => 'maximum'];

                continue;
            }

            if (! $sender->allowsSource($event->source)) {
                $issues[] = ['path' => $prefix.'source', 'rule' => 'is not allowed for this sender'];

                continue;
            }

            if (! $sender->allowsType($event->type)) {
                $issues[] = ['path' => $prefix.'type', 'rule' => 'is not allowed for this sender'];

                continue;
            }

            if ($this->schemas->tooComplex($event->type, $event->data, $branches)) {
                $issues[] = ['path' => $prefix.'data', 'rule' => 'too_complex'];

                continue;
            }

            $schema = $this->schemas->get($event->type);

            if ($schema !== null) {
                [$data, $dropped] = UnknownFields::drop($event->data, $schema);

                if ($dropped !== []) {
                    $this->log->info('Webhook data fields unknown to the schema were dropped.', [
                        'type' => $event->type,
                        'id' => $event->id,
                        'fields' => array_map(static fn (string $f): string => mb_substr($f, 0, 100), array_slice($dropped, 0, 20)),
                    ]);
                }

                $event = $event->withData($data);
            }

            foreach ($this->schemas->validate($event, $branches) as $issue) {
                $issues[] = ['path' => $prefix.$issue['path'], 'rule' => $issue['rule']];
            }

            $checked[] = $event;
        }

        return $issues === [] ? $checked : throw new InvalidEvent($issues);
    }

    private function process(string $profile, CloudEvent $event): void
    {
        $connection = $this->config->get('openapi-events.database.connection');

        $this->database->connection(is_string($connection) ? $connection : null)->transaction(function () use ($profile, $event): void {
            if ($this->inbox->claim($profile, $event->source, $event->id) === Claim::Duplicate) {
                return;
            }

            // Not through get(): event types contain dots.
            $handlers = (array) $this->config->get('openapi-events.receiver.handlers', []);
            $class = $handlers[$event->type] ?? null;

            if (! is_string($class)) {
                $this->log->info('Webhook event has no handler and was ignored.', ['type' => $event->type, 'id' => $event->id]);

                return;
            }

            $handler = $this->container->make($class);

            if (! $handler instanceof EventHandler) {
                throw new RuntimeException("$class is not an EventHandler.");
            }

            $this->context->handling($event, static fn () => $handler->handle($event));
        });
    }

    /**
     * A limit of the request runtime.
     *
     * @param  int<1, 100000>  $default
     * @return int<1, 100000>
     */
    private function limit(string $key, int $default): int
    {
        $value = $this->config->get("openapi.$key");

        return is_int($value) && $value > 0 ? min($value, 100_000) : $default;
    }

    private function integer(string $key, int $default): int
    {
        $value = $this->config->get("openapi-events.receiver.$key");

        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * @param  list<array{path: string, rule: string}>  $issues
     * @param  array<string, string>  $headers
     */
    private function problem(int $status, string $title, array $issues = [], array $headers = []): Response
    {
        $body = ['type' => 'about:blank', 'title' => $title, 'status' => $status] + ($issues === [] ? [] : ['issues' => $issues]);

        return new JsonResponse($body, $status, $headers + ['Content-Type' => 'application/problem+json']);
    }
}
