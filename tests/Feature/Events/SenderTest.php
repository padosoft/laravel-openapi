<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventFactory;
use Padosoft\OpenApi\Events\Security\Resolver;
use Padosoft\OpenApi\Events\Security\Target;
use Padosoft\OpenApi\Events\Security\UnsafeTarget;
use Padosoft\OpenApi\Events\Sender\DeliveryFailed;
use Padosoft\OpenApi\Events\Sender\EndpointDisabled;
use Padosoft\OpenApi\Events\Sender\Endpoints;
use Padosoft\OpenApi\Events\Sender\Outbox;
use Padosoft\OpenApi\Events\Sender\Relay;
use Padosoft\OpenApi\Events\Sender\Scope;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Signature\HttpVerifier;
use Padosoft\OpenApi\Events\Signature\KeySet;
use Padosoft\OpenApi\Events\Signature\RemoteKeySet;
use Padosoft\OpenApi\Events\Signature\SignedRequest;
use Padosoft\OpenApi\Events\Testing\FakeReceiver;
use Padosoft\OpenApi\Events\Testing\FakeResolver;
use Padosoft\OpenApi\Events\Transport\TransportFailure;
use Padosoft\OpenApi\Events\Transport\TransportResult;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class SenderTest extends EventsTestCase
{
    private const URL = 'https://hooks.example.test/in';

    private const TYPE = 'com.example.thing.happened.v1';

    private FakeReceiver $receiver;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->receiver = new FakeReceiver(new HttpVerifier(new KeySet($this->signer->verificationKey())));
        $this->app?->instance(WebhookTransport::class, $this->receiver);
    }

    private function publish(string $url = self::URL): CloudEvent
    {
        app(Endpoints::class)->register(Scope::global(), $url, ['*']);
        $event = app(EventFactory::class)->make(self::TYPE, ['secretive' => 'payload-value']);
        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [$event]));

        return $event;
    }

    private function relay(int $afterSeconds = 0): int
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($afterSeconds));

        return app(Relay::class)->run();
    }

    private function delivery(): object
    {
        return DB::table('openapi_webhook_deliveries')->first() ?? throw new RuntimeException('no delivery');
    }

    public function test_the_outbox_lives_in_the_business_transaction(): void
    {
        app(Endpoints::class)->register(Scope::global(), self::URL, ['*']);
        app(Endpoints::class)->register(Scope::global(), self::URL.'/other', ['com.example.other.v1']);
        $event = app(EventFactory::class)->make(self::TYPE, []);

        try {
            DB::transaction(function () use ($event): void {
                app(Outbox::class)->append(Scope::global(), [$event]);

                throw new RuntimeException('the change failed');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(0, DB::table('openapi_webhook_deliveries')->count());

        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [$event]));
        self::assertSame(1, DB::table('openapi_webhook_deliveries')->count(), 'only the subscriber');

        $this->expectException(LogicException::class);
        app(Outbox::class)->append(Scope::global(), [$event]);
    }

    public function test_every_attempt_has_a_new_signature_and_the_same_event_id(): void
    {
        $event = $this->publish();
        $this->receiver->answer(new TransportResult(500, body: "<b>boom</b>\x00".str_repeat('y', 500)), new TransportFailure('timeout'));

        self::assertSame(1, $this->relay());
        self::assertSame(0, $this->relay(59), 'not due yet');
        self::assertSame(1, $this->relay(1));
        self::assertSame(1, $this->relay(300));
        self::assertSame(0, $this->relay(100_000));

        [$first, $second, $third] = $this->receiver->requests();
        self::assertNotSame($first->header('signature'), $second->header('signature'));
        self::assertNotSame($second->header('signature'), $third->header('signature'));
        self::assertSame([$event->id, $event->id, $event->id], array_column($this->receiver->events(), 'id'));

        $attempts = DB::table('openapi_webhook_attempts')->orderBy('id')->get()->map(static fn (object $r): array => (array) $r)->all();
        self::assertSame(['server_error', 'no_answer', 'delivered'], array_column($attempts, 'outcome'));
        self::assertSame([500, null, 204], array_column($attempts, 'status_code'));
        self::assertSame('timeout', $attempts[1]['error']);
        $extract = $attempts[0]['response_extract'];
        self::assertIsString($extract);
        self::assertStringStartsWith('&lt;b&gt;boom&lt;/b&gt; yyy', $extract);
        self::assertLessThan(260, strlen($extract));
        self::assertStringNotContainsString('payload-value', (string) json_encode($attempts));
    }

    public function test_410_disables_the_endpoint(): void
    {
        Event::fake([EndpointDisabled::class]);
        $this->publish();
        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [app(EventFactory::class)->make(self::TYPE, [])]));
        $this->receiver->answer(new TransportResult(410));

        self::assertSame(1, $this->relay(), 'the second delivery is cancelled');
        self::assertSame(2, DB::table('openapi_webhook_deliveries')->where('status', 'failed')->count());
        self::assertSame(1, DB::table('openapi_webhook_endpoints')->where('disabled_reason', 'gone')->count());
        Event::assertDispatched(EndpointDisabled::class);
    }

    public function test_other_client_errors_and_redirects_stop_after_a_few_tries(): void
    {
        Event::fake([DeliveryFailed::class]);
        $this->publish();
        $this->receiver->answer(
            new TransportResult(400), new TransportResult(302, ['location' => 'http://169.254.169.254/']),
            new TransportResult(404), new TransportResult(422),
        );

        foreach ([0, 60, 300, 900, 3600] as $wait) {
            $this->relay($wait);
        }

        self::assertCount(4, $this->receiver->requests());
        self::assertSame('failed', ((array) $this->delivery())['status']);
        Event::assertDispatched(DeliveryFailed::class);
    }

    public function test_401_keeps_retrying_with_growing_waits_for_24_hours(): void
    {
        $this->publish();
        $this->receiver->answer(...array_fill(0, 20, new TransportResult(401)));
        $start = Carbon::now()->getTimestamp();
        $times = [];

        for ($minute = 0; $minute <= 2000; $minute++) {
            if ($this->relay($minute === 0 ? 0 : 60) === 1) {
                $times[] = Carbon::now()->getTimestamp() - $start;
            }
        }

        self::assertSame([0, 60, 360, 1260, 4860, 15660, 37260, 80460, 86400], $times);
        self::assertSame('failed', ((array) $this->delivery())['status']);
        self::assertSame(['unauthorized'], DB::table('openapi_webhook_attempts')->distinct()->pluck('outcome')->all());
    }

    public function test_the_24_hours_of_401_start_at_the_first_401(): void
    {
        $this->publish();
        $this->receiver->answer(new TransportResult(500), new TransportResult(500), new TransportResult(401));
        $this->relay();
        $this->relay(100_000);
        $this->relay(50_000);

        self::assertSame('pending', ((array) $this->delivery())['status']);
    }

    /** The relay sends, then dies before it can report: here the report is made to fail. */
    public function test_a_delivery_whose_claims_never_finish_is_given_up(): void
    {
        Event::fake([DeliveryFailed::class]);
        config()->set('openapi-events.sender.max_unfinished_claims', 3);
        $this->publish();
        DB::listen(static function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'insert into "openapi_webhook_attempts"') && ! in_array('abandoned', $query->bindings, true)
                && ! in_array('unfinished', $query->bindings, true)) {
                throw new RuntimeException('the process died');
            }
        });

        for ($i = 0; $i < 3; $i++) {
            try {
                $this->relay(121);
                self::fail('the claim should not have finished');
            } catch (RuntimeException) {
            }

            self::assertSame($i + 1, ((array) $this->delivery())['attempts']);
        }

        self::assertSame(0, $this->relay(121), 'given up without sending');
        self::assertSame(0, $this->relay(100_000));
        self::assertCount(3, $this->receiver->requests());
        self::assertSame('failed', ((array) $this->delivery())['status']);
        self::assertSame(
            ['unfinished', 'unfinished', 'abandoned'],
            DB::table('openapi_webhook_attempts')->orderBy('id')->pluck('outcome')->all(),
        );
        Event::assertDispatched(DeliveryFailed::class, static fn (DeliveryFailed $e): bool => $e->outcome->value === 'abandoned');
    }

    public function test_retry_after_is_obeyed(): void
    {
        $this->publish();
        $this->receiver->answer(
            new TransportResult(429, ['retry-after' => '7200']),
            new TransportResult(503, ['retry-after' => 'Sun, 27 Dec 2026 13:00:00 GMT']),
        );

        $this->relay();
        self::assertSame(0, $this->relay(7199));
        self::assertSame(1, $this->relay(1));
        self::assertSame(0, $this->relay(3599));
        self::assertSame(1, $this->relay(1));
    }

    public function test_it_gives_up_after_three_days(): void
    {
        $this->publish();
        $this->receiver->answer(...array_fill(0, 20, new TransportResult(500)));

        for ($i = 0; $i < 20; $i++) {
            $this->relay(43200);
        }

        self::assertSame('failed', ((array) $this->delivery())['status']);
        self::assertCount(7, $this->receiver->requests(), 'every 12 hours from hour 12 to hour 84');
    }

    public function test_the_address_is_checked_again_at_every_attempt(): void
    {
        $this->publish();
        $resolver = app(Resolver::class);
        self::assertInstanceOf(FakeResolver::class, $resolver);
        $resolver->set('hooks.example.test', ['127.0.0.1']);

        $this->relay();

        self::assertSame([], $this->receiver->requests());
        self::assertSame('unsafe_target', DB::table('openapi_webhook_attempts')->value('outcome'));
        $this->expectException(UnsafeTarget::class);
        app(Endpoints::class)->register(Scope::global(), self::URL, ['*']);
    }

    public function test_the_local_setting_counts_only_in_local_and_testing(): void
    {
        config()->set('openapi-events.sender.allow_local_targets_in_development', true);

        foreach (['local', 'testing'] as $environment) {
            $this->app?->instance('env', $environment);
            self::assertGreaterThan(0, app(Endpoints::class)->register(Scope::global(), 'http://127.0.0.1/x', ['*']));
        }

        foreach (['production', 'prod', 'staging', 'Production'] as $environment) {
            $this->app?->instance('env', $environment);

            try {
                app(Endpoints::class)->register(Scope::global(), 'http://127.0.0.1/x', ['*']);
                self::fail($environment);
            } catch (UnsafeTarget) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return list<string> the addresses the relay sent to, in order */
    private function sentTo(): array
    {
        return array_map(static fn (SignedRequest $r): string => $r->targetUri, $this->receiver->requests());
    }

    private function emit(Scope $scope, int $count = 1, string $type = self::TYPE): void
    {
        $events = [];

        for ($i = 0; $i < $count; $i++) {
            $events[] = app(EventFactory::class)->make($type, []);
        }

        DB::transaction(fn () => app(Outbox::class)->append($scope, $events));
    }

    public function test_an_event_reaches_only_the_endpoints_of_its_own_scope(): void
    {
        $endpoints = app(Endpoints::class);
        $endpoints->register(Scope::of('a'), self::URL.'/a', ['*']);
        $endpoints->register(Scope::of('A'), self::URL.'/upper', ['*']);
        $endpoints->register(Scope::of('b'), self::URL.'/b', ['*']);
        $endpoints->register(Scope::global(), self::URL.'/global', ['*']);
        $endpoints->register(Scope::of('global'), self::URL.'/named-global', ['*']);

        $this->emit(Scope::of('a'));
        $this->relay();
        self::assertSame([self::URL.'/a'], $this->sentTo());

        $this->emit(Scope::global());
        $this->relay();
        self::assertSame([self::URL.'/a', self::URL.'/global'], $this->sentTo());
    }

    public function test_an_endpoint_is_out_of_reach_from_another_scope(): void
    {
        $endpoints = app(Endpoints::class);
        $mine = Scope::of('mine');
        $other = Scope::of('other');
        $id = $endpoints->register($mine, self::URL, ['*']);
        $this->emit($mine);
        $this->receiver->answer(...array_fill(0, 4, new TransportResult(400)));

        foreach ([0, 60, 300, 900] as $wait) {
            $this->relay($wait);
        }

        self::assertSame('failed', ((array) $this->delivery())['status']);

        foreach ([$other, Scope::global()] as $stranger) {
            self::assertSame([], $endpoints->all($stranger));
            self::assertFalse($endpoints->pause($stranger, $id));
            self::assertSame(0, $endpoints->retry($stranger, $id));
            self::assertFalse($endpoints->delete($stranger, $id));
        }

        self::assertSame([$id], array_column($endpoints->all($mine), 'id'));
        self::assertTrue($endpoints->all($mine)[0]->active);
        self::assertSame('failed', ((array) $this->delivery())['status']);

        self::assertTrue($endpoints->pause($mine, $id));

        foreach ([$other, Scope::global()] as $stranger) {
            self::assertFalse($endpoints->resume($stranger, $id));
        }

        self::assertFalse($endpoints->all($mine)[0]->active);
        self::assertSame(1, $endpoints->retry($mine, $id));
        self::assertSame(0, $this->relay(), 'paused: it waits');
        self::assertTrue($endpoints->resume($mine, $id));
        self::assertSame(1, $this->relay());
        self::assertSame('delivered', ((array) $this->delivery())['status']);
        self::assertTrue($endpoints->delete($mine, $id));
        self::assertSame([0, 0, 0], [
            DB::table('openapi_webhook_endpoints')->count(),
            DB::table('openapi_webhook_deliveries')->count(),
            DB::table('openapi_webhook_attempts')->count(),
        ]);
    }

    public function test_a_scope_needs_a_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Scope::of('');
    }

    public function test_endpoints_take_turns_and_each_has_a_limit_in_one_run(): void
    {
        $endpoints = app(Endpoints::class);
        $slow = 'https://hooks.example.test/slow';
        $endpoints->register(Scope::global(), $slow, ['com.example.slow.v1']);
        $endpoints->register(Scope::global(), self::URL, [self::TYPE]);
        $this->emit(Scope::global(), 30, 'com.example.slow.v1');
        $this->emit(Scope::global(), 3);

        self::assertSame(8, app(Relay::class)->run(100, 5));
        self::assertSame([$slow, self::URL, $slow, self::URL, $slow, self::URL, $slow, $slow], $this->sentTo());
        self::assertSame(10, app(Relay::class)->run(), 'ten for each endpoint unless said otherwise');

        self::assertSame(0, Artisan::call('openapi-events:relay', ['--per-endpoint' => '2']));
        self::assertStringContainsString('Attempts made: 2', Artisan::output());
        self::assertSame(1, Artisan::call('openapi-events:relay', ['--per-endpoint' => '0']));
    }

    public function test_any_other_answer_starts_the_24_hours_of_401_again(): void
    {
        $this->publish();
        $this->receiver->answer(new TransportResult(401), new TransportResult(500), new TransportResult(401));
        $this->relay();
        $this->relay(60);
        $this->relay(100_000);

        self::assertSame('pending', ((array) $this->delivery())['status']);
    }

    public function test_a_timeout_is_no_answer_and_does_not_start_the_24_hours_again(): void
    {
        $this->publish();
        $this->receiver->answer(new TransportResult(401), new TransportFailure('timeout'), new TransportResult(401));
        $this->relay();
        $this->relay(60);
        $this->relay(100_000);

        self::assertSame('failed', ((array) $this->delivery())['status']);
    }

    /** The lease runs out during a slow send and another relay finishes the delivery. */
    public function test_a_relay_that_lost_its_lease_cannot_change_the_delivery(): void
    {
        $this->publish();
        $calls = 0;
        $this->app?->instance(WebhookTransport::class, $this->transport(function () use (&$calls): TransportResult {
            if (++$calls > 1) {
                return new TransportResult(204);
            }

            self::assertSame(1, $this->relay(121));

            return new TransportResult(500);
        }));

        $this->relay();

        self::assertSame(2, $calls);
        self::assertSame('delivered', ((array) $this->delivery())['status']);
    }

    /** Another process takes the delivery between our reading it and our leasing it. */
    public function test_a_delivery_leased_meanwhile_is_not_taken(): void
    {
        $this->publish();
        $taken = false;
        DB::listen(static function (QueryExecuted $query) use (&$taken): void {
            if (! $taken && str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'openapi_webhook_deliveries')) {
                $taken = true;
                DB::table('openapi_webhook_deliveries')->update([
                    'lock_token' => 'another', 'locked_until' => Carbon::now()->getTimestamp() + 100,
                ]);
            }
        });

        self::assertSame(0, $this->relay());
        self::assertTrue($taken);
        self::assertSame([], $this->receiver->requests());
    }

    public function test_an_endpoint_deleted_while_its_delivery_is_sent_does_not_end_the_run(): void
    {
        $endpoints = app(Endpoints::class);
        $first = $endpoints->register(Scope::of('one'), self::URL.'/one', ['*']);
        $endpoints->register(Scope::of('two'), self::URL.'/two', ['*']);
        $this->emit(Scope::of('one'), 1);
        $this->emit(Scope::of('two'), 1);
        $sends = 0;
        $this->app?->instance(WebhookTransport::class, $this->transport(function () use (&$sends, $endpoints, $first): TransportResult {
            if (++$sends === 1) {
                $endpoints->delete(Scope::of('one'), $first);
            }

            return new TransportResult(204);
        }));
        $log = Log::spy();

        self::assertSame(2, $this->relay());

        self::assertSame(['delivered'], DB::table('openapi_webhook_deliveries')->pluck('status')->all());
        self::assertSame(1, DB::table('openapi_webhook_attempts')->count());
        $log->shouldNotHaveReceived('error');
    }

    /** @return iterable<string, array{class-string, int}> */
    public static function failingListeners(): iterable
    {
        yield 'on a failed delivery' => [DeliveryFailed::class, 400];
        yield 'on a disabled endpoint' => [EndpointDisabled::class, 410];
    }

    /** @param class-string $event */
    #[DataProvider('failingListeners')]
    public function test_a_listener_that_throws_does_not_end_the_run(string $event, int $status): void
    {
        foreach (['one', 'two'] as $scope) {
            app(Endpoints::class)->register(Scope::of($scope), self::URL.'/'.$scope, ['*']);
            $this->emit(Scope::of($scope), 1);
        }

        $this->app?->instance(WebhookTransport::class, $this->transport(static fn (): TransportResult => new TransportResult($status)));
        Event::listen($event, static fn () => throw new RuntimeException('listener'));
        $givenUp = 0;
        Event::listen(DeliveryFailed::class, static function () use (&$givenUp): void {
            $givenUp++;
        });
        // The last answer the sender allows: this one gives the delivery up.
        DB::table('openapi_webhook_deliveries')->update(['client_errors' => 100]);

        self::assertSame(2, $this->relay());
        self::assertSame(['failed', 'failed'], DB::table('openapi_webhook_deliveries')->pluck('status')->all());
        // One failing listener does not keep the next event from being announced.
        self::assertSame($event === DeliveryFailed::class ? 0 : 2, $givenUp);
    }

    public function test_a_delivery_that_cannot_be_recorded_does_not_end_the_run(): void
    {
        foreach (['one', 'two'] as $scope) {
            app(Endpoints::class)->register(Scope::of($scope), self::URL.'/'.$scope, ['*']);
            $this->emit(Scope::of($scope), 1);
        }

        $this->app?->instance(WebhookTransport::class, $this->transport(static fn (): TransportResult => new TransportResult(204)));
        $failed = false;
        DB::listen(static function (QueryExecuted $query) use (&$failed): void {
            if (! $failed && str_starts_with($query->sql, 'insert into "openapi_webhook_attempts"')) {
                $failed = true;

                throw new RuntimeException('the database went away');
            }
        });

        self::assertSame(2, $this->relay());
        self::assertSame(['delivered', 'pending'], DB::table('openapi_webhook_deliveries')->orderBy('status')->pluck('status')->all());
    }

    private function transport(\Closure $answer): WebhookTransport
    {
        return new class($answer) implements WebhookTransport
        {
            public function __construct(private readonly \Closure $answer) {}

            public function send(string $method, Target $target, array $headers, string $body, int $maxResponseBytes): TransportResult
            {
                $result = ($this->answer)();

                return $result instanceof TransportResult ? $result : throw new RuntimeException('no answer');
            }
        };
    }

    public function test_known_keys_are_served_while_the_set_is_fetched_or_its_host_is_down(): void
    {
        $jwks = $this->key['jwks'];
        $answer = static fn (): TransportResult => new TransportResult(200, body: $jwks);
        $this->app?->instance(WebhookTransport::class, $this->transport(function () use (&$answer): TransportResult {
            return $answer();
        }));
        $keys = app(RemoteKeySet::class, ['url' => 'https://hooks.example.test/jwks']);
        self::assertNotNull($keys->find('2026-12'));

        // While one request fetches, another is served the known key.
        Carbon::setTestNow(Carbon::now()->addSeconds(3601));
        $meanwhile = null;
        $answer = static function () use (&$meanwhile, $keys, $jwks): TransportResult {
            $meanwhile = $keys->find('2026-12');

            return new TransportResult(200, body: $jwks);
        };
        self::assertNotNull($keys->find('2026-12'));
        self::assertNotNull($meanwhile);

        $answer = static fn (): TransportResult => throw new TransportFailure('timeout');
        Carbon::setTestNow(Carbon::now()->addSeconds(86_399));
        self::assertNotNull($keys->find('2026-12'), 'down, fetched less than 24 hours ago');
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        self::assertNull($keys->find('2026-12'), '24 hours are over');
    }

    public function test_a_removed_key_ends_at_the_next_successful_fetch(): void
    {
        $body = $this->key['jwks'];
        $this->app?->instance(WebhookTransport::class, $this->transport(function () use (&$body): TransportResult {
            return new TransportResult(200, body: $body);
        }));
        $keys = app(RemoteKeySet::class, ['url' => 'https://hooks.example.test/jwks']);
        self::assertNotNull($keys->find('2026-12'));

        $body = '{"keys":[]}';
        self::assertNotNull($keys->find('2026-12'), 'still fresh');
        Carbon::setTestNow(Carbon::now()->addSeconds(3601));
        self::assertNull($keys->find('2026-12'));
    }

    public function test_a_fetched_set_with_an_hmac_secret_is_refused_whole(): void
    {
        $secret = '{"kty":"oct","kid":"shared","k":"'.str_repeat('a', 43).'"}';
        $public = substr($this->key['jwks'], strlen('{"keys":['), -2);
        $body = '{"keys":['.$public.','.$secret.']}';
        $this->app?->instance(WebhookTransport::class, $this->transport(function () use (&$body): TransportResult {
            return new TransportResult(200, body: $body);
        }));
        $keys = app(RemoteKeySet::class, ['url' => 'https://hooks.example.test/jwks']);

        self::assertNull($keys->find('shared'));
        self::assertNull($keys->find('2026-12'), 'nothing of such a set counts');

        // It is a failed fetch: what was known before stays.
        $body = $this->key['jwks'];
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        self::assertNotNull($keys->find('2026-12'));
        $body = '{"keys":['.$secret.']}';
        Carbon::setTestNow(Carbon::now()->addSeconds(3601));
        self::assertNotNull($keys->find('2026-12'));
        self::assertNull($keys->find('shared'));
    }

    public function test_an_hmac_endpoint_has_an_encrypted_secret_and_its_own_signature(): void
    {
        $secret = str_repeat('s', 40);
        $this->receiver = new FakeReceiver(new HttpVerifier(new KeySet(HttpSigner::hmac('h1', $secret)->verificationKey())));
        $this->app?->instance(WebhookTransport::class, $this->receiver);
        app(Endpoints::class)->register(Scope::global(), self::URL, ['*'], 'h1', $secret);
        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [app(EventFactory::class)->make(self::TYPE, [])]));

        self::assertSame(0, Artisan::call('openapi-events:relay'));
        self::assertStringContainsString('Attempts made: 1', Artisan::output());

        self::assertSame('delivered', ((array) $this->delivery())['status']);
        self::assertStringNotContainsString($secret, (string) json_encode(DB::table('openapi_webhook_endpoints')->get()));
        self::assertSame(1, Artisan::call('openapi-events:relay', ['--limit' => '0']));

        $this->expectException(InvalidArgumentException::class);
        app(Endpoints::class)->register(Scope::global(), self::URL, ['*'], 'h1', 'short');
    }

    public function test_public_keys_are_published_and_can_be_fetched_by_a_receiver(): void
    {
        $response = $this->get('/.well-known/jwks.json')->assertOk()->assertHeader('Content-Type', 'application/jwk-set+json');
        $jwks = (string) $response->getContent();
        self::assertNotNull(KeySet::fromJwkSet($jwks)->find('2026-12'));
        self::assertStringNotContainsString($this->key['privateKey'], $jwks);

        $fake = (new FakeReceiver)->answer(new TransportResult(200, body: $jwks));
        $this->app?->instance(WebhookTransport::class, $fake);
        $keys = app(RemoteKeySet::class, ['url' => 'https://hooks.example.test/jwks']);

        self::assertNotNull($keys->find('2026-12'));
        self::assertNotNull($keys->find('2026-12'));
        self::assertNull($keys->find('made-up'));
        self::assertNull($keys->find('made-up-2'));
        self::assertCount(1, $fake->requests(), 'cached, and unknown ids cannot force a fetch within a minute');
    }
}
