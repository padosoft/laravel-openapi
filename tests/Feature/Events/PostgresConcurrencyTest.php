<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventFactory;
use Padosoft\OpenApi\Events\Sender\Endpoints;
use Padosoft\OpenApi\Events\Sender\Outbox;
use Padosoft\OpenApi\Events\Sender\Scope;
use Padosoft\OpenApi\Events\Testing\Webhooks;
use Padosoft\OpenApi\Tests\Feature\Events\Support\Database;
use Padosoft\OpenApi\Tests\Feature\Events\Support\RecordingHandler;

/** Real locking: several PHP processes against one PostgreSQL. */
final class PostgresConcurrencyTest extends EventsTestCase
{
    private const TYPE = 'com.example.thing.happened.v1';

    private const URL = 'http://localhost/hooks';

    /** @var list<string> */
    private array $files = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if (getenv('OPENAPI_TEST_PGSQL_URL') !== false) {
            Database::configure($app->make(Repository::class), true);
        }
    }

    protected function setUp(): void
    {
        if (getenv('OPENAPI_TEST_PGSQL_URL') === false) {
            self::markTestSkipped('Set OPENAPI_TEST_PGSQL_URL to a disposable PostgreSQL to test locking with several processes.');
        }

        parent::setUp();

        Schema::create('test_effects', function (Blueprint $table): void {
            $table->string('event_id');
            $table->integer('pid');
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            array_map(unlink(...), [$file, ...(glob($file.'.*') ?: [])]);
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $job
     * @return list<array{output: string, exit: int, errors: string}>
     */
    private function workers(int $count, string $mode, array $job): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'openapi-events');
        $this->files[] = $file;
        file_put_contents($file, json_encode($job + [
            'appKey' => config('app.key'),
            'workers' => $count,
            'config' => [
                'openapi-events.signing.key_id' => '2026-12',
                'openapi-events.signing.private_key' => $this->key['privateKey'],
                'openapi-events.receiver.profiles.default' => [
                    'url' => self::URL,
                    'keys' => $this->key['jwks'],
                    'allowed_sources' => ['urn:test:app'],
                    'allowed_types' => [self::TYPE],
                ],
                'openapi-events.receiver.handlers' => [self::TYPE => RecordingHandler::class],
            ],
        ], JSON_THROW_ON_ERROR));

        $processes = [];

        // Standard error goes to a file. Nobody reads it while the parent waits for standard
        // output, and a child that filled a pipe would block for good.
        for ($i = 0; $i < $count; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'extension=pdo_pgsql', '-d', 'display_errors=stderr', __DIR__.'/Support/worker.php', $mode, $file],
                [1 => ['pipe', 'w'], 2 => ['file', $file.'.err.'.$i, 'w']],
                $pipes,
            ) ?: self::fail('no process');
            $processes[] = [$process, $pipes, $file.'.err.'.$i];
        }

        $results = [];

        foreach ($processes as [$process, $pipes, $log]) {
            $output = (string) stream_get_contents($pipes[1]);
            $exit = proc_close($process);
            $results[] = ['output' => trim($output), 'exit' => $exit, 'errors' => substr((string) file_get_contents($log), -2000)];
        }

        return $results;
    }

    /** @return array<string, mixed> */
    private function delivery(CloudEvent $event): array
    {
        $request = Webhooks::request($this->signer, self::URL, $event);

        return ['url' => self::URL, 'body' => $request->body, 'server' => Webhooks::server($request)];
    }

    /**
     * Every process boots from the same Testbench skeleton. Workers that write its provider
     * manifest collide with each other: on Windows one of them dies while booting.
     */
    public function test_workers_leave_the_shared_provider_manifest_alone(): void
    {
        $manifest = base_path('bootstrap/cache/services.php');
        $before = (string) file_get_contents($manifest);

        $this->workers(1, 'relay', []);

        clearstatcache();
        self::assertSame($before, (string) file_get_contents($manifest));
    }

    public function test_the_same_event_delivered_five_times_in_parallel_has_one_effect(): void
    {
        $event = app(EventFactory::class)->make(self::TYPE, []);

        $results = $this->workers(5, 'receive', $this->delivery($event));

        self::assertSame(array_fill(0, 5, '204'), array_column($results, 'output'), (string) json_encode($results));
        self::assertSame(1, DB::table('test_effects')->count());
    }

    public function test_a_process_that_dies_mid_work_neither_loses_nor_repeats_the_event(): void
    {
        $job = $this->delivery(app(EventFactory::class)->make(self::TYPE, []));

        self::assertSame(3, $this->workers(1, 'receive', ['die' => true] + $job)[0]['exit']);
        self::assertSame([0, 0], [DB::table('test_effects')->count(), DB::table('openapi_inbox')->count()]);

        $retries = [...$this->workers(1, 'receive', $job), ...$this->workers(1, 'receive', $job)];
        self::assertSame(['204', '204'], array_column($retries, 'output'));
        self::assertSame(1, DB::table('test_effects')->count());
    }

    public function test_a_delivery_that_kills_every_relay_is_given_up(): void
    {
        app(Endpoints::class)->register(Scope::global(), 'https://hooks.example.test/in', ['*']);
        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [app(EventFactory::class)->make(self::TYPE, [])]));
        $job = ['die' => true, 'extra' => [
            'openapi-events.sender.lease' => 1,
            'openapi-events.sender.max_unfinished_claims' => 3,
        ]];

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(3, $this->workers(1, 'relay', $job)[0]['exit']);
            sleep(2);
        }

        $after = $this->workers(1, 'relay', $job)[0];

        self::assertSame(['0', 0], [$after['output'], $after['exit']]);
        self::assertSame('failed', DB::table('openapi_webhook_deliveries')->value('status'));
        self::assertSame(3, DB::table('openapi_webhook_deliveries')->value('attempts'));
        self::assertSame('abandoned', DB::table('openapi_webhook_attempts')->orderByDesc('id')->value('outcome'));
    }

    public function test_two_relays_send_every_delivery_exactly_once(): void
    {
        app(Endpoints::class)->register(Scope::global(), 'https://hooks.example.test/in', ['*']);
        $events = array_map(static fn (): CloudEvent => app(EventFactory::class)->make(self::TYPE, []), range(1, 30));
        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), $events));

        $results = $this->workers(2, 'relay', []);
        $sent = array_map(intval(...), array_column($results, 'output'));

        self::assertSame([0, 0], array_column($results, 'exit'), (string) json_encode($results));
        self::assertSame(30, array_sum($sent));
        self::assertSame(30, DB::table('test_effects')->distinct()->count('event_id'));
        self::assertSame(30, DB::table('test_effects')->count());
        self::assertSame(2, DB::table('test_effects')->distinct()->count('pid'), (string) json_encode($results));
        self::assertSame(30, DB::table('openapi_webhook_deliveries')->where('status', 'delivered')->count());
    }
}
