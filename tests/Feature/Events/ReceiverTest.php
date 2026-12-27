<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use LogicException;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventFactory;
use Padosoft\OpenApi\Events\EventSchemas;
use Padosoft\OpenApi\Events\Receiver\EventHandler;
use Padosoft\OpenApi\Events\Receiver\HopLimitExceeded;
use Padosoft\OpenApi\Events\Signature\Base64Url;
use Padosoft\OpenApi\Events\Signature\ContentDigest;
use Padosoft\OpenApi\Events\Signature\EventVerifier;
use Padosoft\OpenApi\Events\Signature\Rejection;
use Padosoft\OpenApi\Events\Signature\SignatureBase;
use Padosoft\OpenApi\Events\Signature\SignatureRejected;
use Padosoft\OpenApi\Events\Signature\SignedRequest;
use Padosoft\OpenApi\Events\Signature\VerifiedSignature;
use Padosoft\OpenApi\Events\StructuredFields\InnerList;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\Serializer;
use Padosoft\OpenApi\Events\Testing\Webhooks;
use Padosoft\OpenApi\Events\WebhookRoute;
use Padosoft\OpenApi\Tests\Feature\Events\Support\RecordingHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class ReceiverTest extends EventsTestCase
{
    private const URL = 'http://localhost/hooks?b=2&a=1';

    private const TYPE = 'com.example.thing.happened.v1';

    protected function setUp(): void
    {
        parent::setUp();

        RecordingHandler::$fail = RecordingHandler::$die = false;
        RecordingHandler::$last = null;
        Schema::create('test_effects', function (Blueprint $table): void {
            $table->string('event_id');
            $table->integer('pid');
        });
        WebhookRoute::post('hooks');
        config()->set('openapi-events.receiver.handlers', [self::TYPE => RecordingHandler::class]);
    }

    /** @param array<string, mixed> $data */
    private function event(array $data = ['name' => 'x']): CloudEvent
    {
        return app(EventFactory::class)->make(self::TYPE, $data);
    }

    /** @return TestResponse<Response> */
    private function deliver(SignedRequest $request): TestResponse
    {
        return $this->call('POST', $request->targetUri, [], [], [], Webhooks::server($request), $request->body);
    }

    private function effects(): int
    {
        return DB::table('test_effects')->count();
    }

    public function test_a_signed_event_has_one_effect_however_often_it_arrives(): void
    {
        $event = $this->event();

        $this->deliver(Webhooks::request($this->signer, self::URL, $event))->assertNoContent();
        $this->deliver(Webhooks::request($this->signer, self::URL, $event))->assertNoContent();

        self::assertSame(1, $this->effects());
        self::assertSame($event->id, RecordingHandler::$last?->id);
    }

    public function test_a_failing_handler_leaves_nothing_behind_so_the_retry_works(): void
    {
        $request = Webhooks::request($this->signer, self::URL, $this->event());

        RecordingHandler::$fail = true;
        $this->deliver($request)->assertStatus(500);
        self::assertSame(0, $this->effects());
        self::assertSame(0, DB::table('openapi_inbox')->count());

        RecordingHandler::$fail = false;
        $this->deliver($request)->assertNoContent();
        self::assertSame(1, $this->effects());
    }

    public function test_any_handler_failure_answers_500_so_the_sender_retries(): void
    {
        app()->instance('missing', new class implements EventHandler
        {
            public function handle(CloudEvent $event): void
            {
                throw new ModelNotFoundException;
            }
        });
        config()->set('openapi-events.receiver.handlers', [self::TYPE => 'missing']);

        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event()))->assertStatus(500);
        self::assertSame(0, DB::table('openapi_inbox')->count());
    }

    public function test_every_signature_failure_answers_the_same_and_logs_the_reason(): void
    {
        $log = Log::spy();
        $good = Webhooks::request($this->signer, self::URL, $this->event());
        $stranger = Webhooks::key('2026-12')['signer'];

        $answers = [
            $this->deliver(new SignedRequest('POST', self::URL, [], $good->body)),
            $this->deliver(new SignedRequest('POST', self::URL, $good->headers, $good->body.' ')),
            $this->deliver(Webhooks::request($this->signer, 'http://localhost/hooks?a=1&b=2', $this->event())),
            $this->deliver(Webhooks::request($stranger, self::URL, $this->event())),
        ];

        foreach ($answers as $answer) {
            $answer->assertStatus(401)->assertHeader('WWW-Authenticate', 'Signature');
            self::assertSame($answers[0]->getContent(), $answer->getContent());
        }

        self::assertSame(0, $this->effects());

        foreach (['signature_missing', 'digest_mismatch', 'bad_signature'] as $reason) {
            $log->shouldHaveReceived('warning')->withArgs(
                static fn (string $message, array $context): bool => ($context['reason'] ?? null) === $reason,
            );
        }
    }

    public function test_a_body_over_the_limit_is_413_before_any_signature_work(): void
    {
        app()->instance('never', new class implements EventVerifier
        {
            public function verify(SignedRequest $request): VerifiedSignature
            {
                throw new LogicException('the verifier must not be reached');
            }
        });
        config()->set('openapi-events.receiver.profiles.default.verifier', 'never');
        config()->set('openapi-events.receiver.max_bytes', 100);
        $log = Log::spy();

        // By its real length, and by its declared length alone.
        $this->deliver(new SignedRequest('POST', self::URL, [], str_repeat('x', 101)))->assertStatus(413);
        $this->call('POST', self::URL, [], [], [], ['CONTENT_LENGTH' => '101'], '')->assertStatus(413);

        $log->shouldHaveReceived('warning')->twice();
        self::assertSame(0, $this->effects());
    }

    public function test_the_order_of_answers_is_size_method_signature_media_type_content(): void
    {
        Route::any('any', static fn (): string => 'never')->middleware('openapi.webhook');
        config()->set('openapi-events.receiver.profiles.default.url', 'http://localhost/any');
        $good = Webhooks::request($this->signer, 'http://localhost/any', $this->event());
        $wrongType = Webhooks::raw($this->signer, 'http://localhost/any', '{', 'text/plain');

        $this->get('/any')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->call('PUT', '/any', [], [], [], Webhooks::server($good), $good->body)->assertStatus(405);
        $this->deliver(new SignedRequest('POST', 'http://localhost/any', ['content-type' => 'text/plain'], '{'))->assertStatus(401);
        $this->deliver($wrongType)->assertStatus(415);
        self::assertSame(0, $this->effects());
        $this->deliver($good)->assertNoContent();
    }

    public function test_bad_content_is_422_and_nothing_of_a_batch_is_processed(): void
    {
        config()->set('openapi-events.receiver.max_batch', 2);
        app(EventSchemas::class)->register(self::TYPE, [
            'type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']],
        ]);
        $good = $this->event();
        $bad = $this->event(['name' => 7]);

        $this->deliver(Webhooks::request($this->signer, self::URL, [$good, $bad]))
            ->assertStatus(422)->assertJsonPath('issues.0.path', '1.data.name');
        $this->deliver(Webhooks::request($this->signer, self::URL, [$good, $good, $good]))->assertStatus(422);
        $this->deliver(Webhooks::raw($this->signer, self::URL, '{'))->assertStatus(422);
        $this->deliver(Webhooks::raw($this->signer, self::URL, $good->toJson(), 'application/json'))->assertStatus(415);
        self::assertSame(0, $this->effects());

        $this->deliver(Webhooks::request($this->signer, self::URL, [$good, $this->event()]))->assertNoContent();
        self::assertSame(2, $this->effects());
    }

    /** @return array<string, mixed> a union that leads back to itself: every level doubles the work */
    private static function recursiveSchema(): array
    {
        $node = static fn (string $kind): array => ['type' => 'object', 'required' => ['k'], 'properties' => [
            'k' => ['const' => $kind], 'c' => ['$ref' => '#/$defs/N'],
        ]];

        return [
            '$defs' => ['N' => ['anyOf' => [$node('a'), $node('b')]]],
            'type' => 'object', 'properties' => ['tree' => ['$ref' => '#/$defs/N']],
        ];
    }

    private static function tree(int $levels): stdClass
    {
        $json = '{"tree":'.str_repeat('{"k":"a","c":', $levels).'{"k":"a"}'.str_repeat('}', $levels).'}';
        $tree = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $tree);

        return $tree;
    }

    public function test_data_too_costly_to_check_is_422_before_any_work_on_it(): void
    {
        app(EventSchemas::class)->register(self::TYPE, self::recursiveSchema());
        $data = self::tree(24);
        $data->unknown = 1;
        $event = new CloudEvent('costly', 'urn:test:app', self::TYPE, $data);
        $log = Log::spy();

        $this->deliver(Webhooks::request($this->signer, self::URL, $event))
            ->assertStatus(422)->assertJsonPath('issues.0', ['path' => 'data', 'rule' => 'too_complex']);
        // Refused before unknown fields were even looked for.
        $log->shouldNotHaveReceived('info');

        $small = new CloudEvent('small', 'urn:test:app', self::TYPE, self::tree(3));
        $this->deliver(Webhooks::request($this->signer, self::URL, $small))->assertNoContent();

        config()->set('openapi.max_union_branches', 4);
        $other = new CloudEvent('other', 'urn:test:app', self::TYPE, self::tree(3));
        $this->deliver(Webhooks::request($this->signer, self::URL, $other))->assertStatus(422);
    }

    public function test_a_body_nested_deeper_than_the_request_limit_is_422(): void
    {
        config()->set('openapi.max_body_depth', 5);
        $body = static fn (int $levels): string => '{"specversion":"1.0","id":"d'.$levels.'","source":"urn:test:app","type":"'.self::TYPE
            .'","data":'.str_repeat('{"a":', $levels - 1).'1'.str_repeat('}', $levels - 1).'}';

        $this->deliver(Webhooks::raw($this->signer, self::URL, $body(6)))
            ->assertStatus(422)->assertJsonPath('issues.0', ['path' => '$', 'rule' => 'too_deep']);
        $this->deliver(Webhooks::raw($this->signer, self::URL, $body(5)))->assertNoContent();
    }

    public function test_a_verifier_of_the_application_sees_every_header(): void
    {
        app()->instance('legacy', new class implements EventVerifier
        {
            public function verify(SignedRequest $request): VerifiedSignature
            {
                return $request->header('x-legacy-signature') === 'abc'
                    ? new VerifiedSignature('legacy', time())
                    : throw new SignatureRejected(Rejection::Missing);
            }
        });
        config()->set('openapi-events.receiver.profiles.default.verifier', 'legacy');

        $this->deliver(new SignedRequest('POST', self::URL, [
            'content-type' => CloudEvent::MEDIA_TYPE, 'x-legacy-signature' => 'abc',
        ], $this->event()->toJson()))->assertNoContent();
    }

    public function test_a_signature_may_cover_further_headers(): void
    {
        $body = $this->event()->toJson();
        $headers = ['content-type' => CloudEvent::MEDIA_TYPE, 'content-digest' => ContentDigest::of($body), 'x-request-id' => 'abc'];
        $input = new InnerList(
            array_map(static fn (string $name): Item => new Item($name), ['@method', '@target-uri', 'content-type', 'content-digest', 'x-request-id']),
            ['created' => Carbon::now()->getTimestamp(), 'keyid' => '2026-12', 'alg' => 'ed25519', 'tag' => 'padosoft-webhook'],
        );
        $seed = Base64Url::decode($this->key['privateKey']);
        if ($seed === null || $seed === '') {
            self::fail('nothing to sign with');
        }
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        $base = SignatureBase::build(new SignedRequest('POST', self::URL, $headers, $body), $input);
        self::assertIsString($base);
        $headers['signature-input'] = 'sig1='.Serializer::innerList($input);
        $headers['signature'] = 'sig1=:'.base64_encode(sodium_crypto_sign_detached($base, $secret)).':';

        $this->deliver(new SignedRequest('POST', self::URL, $headers, $body))->assertNoContent();
    }

    public function test_unknown_data_fields_are_dropped_not_refused(): void
    {
        app(EventSchemas::class)->register(self::TYPE, [
            'type' => 'object', 'additionalProperties' => false, 'properties' => ['name' => ['type' => 'string']],
        ]);
        $log = Log::spy();

        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event(['name' => 'x', 'added_later' => 1])))->assertNoContent();

        self::assertSame(['name' => 'x'], RecordingHandler::$last?->dataArray());
        $log->shouldHaveReceived('info')->withArgs(
            static fn (string $message, array $context): bool => ($context['fields'] ?? null) === ['data.added_later'],
        );
    }

    public function test_a_loop_between_two_apps_stops_at_the_limit(): void
    {
        Event::fake([HopLimitExceeded::class]);
        $handled = 0;
        $next = null;

        // Each handled event causes another, as two apps answering each other would.
        app()->instance('loop', new class(function (CloudEvent $event) use (&$handled, &$next): void {
            $handled++;
            $next = app(EventFactory::class)->make($event->type, []);
        }) implements EventHandler
        {

            public function __construct(private readonly \Closure $then) {}

            public function handle(CloudEvent $event): void
            {
                ($this->then)($event);
            }
        });
        config()->set('openapi-events.receiver.handlers', [self::TYPE => 'loop']);

        $event = $this->event();

        for ($i = 0; $i < 20; $i++) {
            if ($this->deliver(Webhooks::request($this->signer, self::URL, $event))->getStatusCode() !== 204) {
                break;
            }

            self::assertInstanceOf(CloudEvent::class, $next);
            $event = $next;
        }

        self::assertSame(9, $handled, 'hop counts 0 to 8');
        self::assertSame(9, $event->hopCount);
        Event::assertDispatched(HopLimitExceeded::class);
    }

    public function test_a_sender_may_be_limited_to_its_own_sources(): void
    {
        config()->set('openapi-events.receiver.profiles.default.allowed_sources', ['urn:someone:else']);

        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event()))->assertStatus(422);
        self::assertSame(0, $this->effects());
    }

    private function hit(SignedRequest $request, string $url): int
    {
        return $this->call('POST', $url, [], [], [], Webhooks::server($request), $request->body)->getStatusCode();
    }

    public function test_a_delivery_made_for_another_receiver_is_refused_whatever_the_host_says(): void
    {
        $theirs = Webhooks::request($this->signer, 'https://attacker.example/hooks?b=2&a=1', $this->event());

        // The Host header, the scheme and the address of the request are the caller's choice.
        self::assertSame(401, $this->hit($theirs, 'https://attacker.example/hooks?b=2&a=1'));
        self::assertSame(0, $this->effects());

        // The same from our side: what counts is the configured address, not the request's.
        $ours = Webhooks::request($this->signer, self::URL, $this->event());
        self::assertSame(204, $this->hit($ours, 'https://proxy.internal/hooks'));
        self::assertSame(1, $this->effects());
    }

    public function test_several_public_addresses_are_a_list_and_are_read_as_the_sender_writes_them(): void
    {
        config()->set('openapi-events.receiver.profiles.default.url', [
            'https://one.example/hooks', 'HTTPS://Two.Example:443/a/../hooks',
        ]);

        foreach (['https://one.example/hooks', 'https://two.example/hooks'] as $url) {
            self::assertSame(204, $this->hit(Webhooks::request($this->signer, $url, $this->event()), '/hooks'));
        }

        self::assertSame(401, $this->hit(Webhooks::request($this->signer, self::URL, $this->event()), self::URL));
        self::assertSame(2, $this->effects());
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function missing(): iterable
    {
        yield 'no url' => ['url', null];
        yield 'empty url list' => ['url', []];
        yield 'not a url' => ['url', '/hooks'];
        yield 'one bad url in a list' => ['url', ['http://localhost/hooks', 5]];
        yield 'no sources' => ['allowed_sources', null];
        yield 'empty sources' => ['allowed_sources', []];
        yield 'no types' => ['allowed_types', null];
        yield 'empty types' => ['allowed_types', []];
        yield 'no keys' => ['keys', null];
    }

    #[DataProvider('missing')]
    public function test_a_profile_without_a_required_setting_accepts_nothing(string $key, mixed $value): void
    {
        config()->set('openapi-events.receiver.profiles.other', ['url' => 'http://localhost/other']);
        config()->set("openapi-events.receiver.profiles.default.$key", $value);
        Exceptions::fake();

        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event()))->assertStatus(500);
        self::assertSame(0, $this->effects());
        Exceptions::assertReported(InvalidArgumentException::class);
    }

    public function test_the_only_sender_needs_no_list_of_types(): void
    {
        config()->set('openapi-events.receiver.profiles.default.allowed_types', []);
        $unheard = new CloudEvent('1', 'urn:test:app', 'com.example.unheard.v1', (object) []);

        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event()))->assertNoContent();
        $this->deliver(Webhooks::request($this->signer, self::URL, $unheard))->assertNoContent();
        self::assertSame(1, $this->effects(), 'its handlers are the list');
    }

    public function test_any_source_and_any_type_must_be_written_out(): void
    {
        config()->set('openapi-events.receiver.profiles.default.allowed_sources', ['*']);
        config()->set('openapi-events.receiver.profiles.default.allowed_types', ['*']);
        $event = new CloudEvent('1', 'urn:anyone', 'com.example.unheard.v1', (object) []);

        $this->deliver(Webhooks::request($this->signer, self::URL, $event))->assertNoContent();
    }

    public function test_a_type_outside_the_profile_is_refused_before_any_handler(): void
    {
        config()->set('openapi-events.receiver.profiles.default.allowed_types', ['com.example.other.v1']);

        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event()))
            ->assertStatus(422)->assertJsonPath('issues.0.path', 'type');
        self::assertSame(0, $this->effects());
        self::assertSame(0, DB::table('openapi_inbox')->count());
    }

    public function test_one_sender_cannot_send_or_suppress_an_event_of_another(): void
    {
        $partner = Webhooks::key('partner-1');
        config()->set('openapi-events.receiver.profiles.partner', [
            'url' => 'http://localhost/partner',
            'keys' => $partner['jwks'],
            'allowed_sources' => ['*'],
            'allowed_types' => [self::TYPE],
        ]);
        WebhookRoute::post('partner', 'partner');
        $real = new CloudEvent('inv-1001', 'urn:test:app', self::TYPE, (object) ['name' => 'real']);
        $copy = new CloudEvent('inv-1001', 'urn:test:app', self::TYPE, (object) ['name' => 'copy']);

        // The partner's signature is worth nothing at our other address.
        self::assertSame(401, $this->hit(Webhooks::request($partner['signer'], self::URL, $copy), self::URL));
        self::assertSame(204, $this->hit(Webhooks::request($partner['signer'], 'http://localhost/partner', $copy), '/partner'));
        $this->deliver(Webhooks::request($this->signer, self::URL, $real))->assertNoContent();

        self::assertSame(['name' => 'real'], RecordingHandler::$last?->dataArray());
        self::assertSame(2, $this->effects());
    }

    public function test_routes_can_be_cached_with_the_published_keys_and_a_webhook(): void
    {
        $routes = app(Router::class)->getRoutes();
        self::assertInstanceOf(RouteCollection::class, $routes);

        // What route:cache does, without writing into the shared test skeleton.
        foreach ($routes->getRoutes() as $route) {
            $route->prepareForSerialization();
        }

        app(Router::class)->setCompiledRoutes($routes->compile());

        $this->get('/.well-known/jwks.json')->assertOk()->assertHeader('Content-Type', 'application/jwk-set+json');
        $this->deliver(Webhooks::request($this->signer, self::URL, $this->event()))->assertNoContent();
        self::assertSame(1, $this->effects());
    }
}
