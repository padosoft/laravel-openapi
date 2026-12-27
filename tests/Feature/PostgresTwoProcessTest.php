<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookEndpoint;
use Padosoft\OpenApi\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Two PHP processes against one PostgreSQL database. */
final class PostgresTwoProcessTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        if (getenv('OPENAPI_TEST_PGSQL_URL') === false) {
            self::markTestSkipped('Set OPENAPI_TEST_PGSQL_URL to a disposable PostgreSQL to test locking with two processes.');
        }

        parent::setUp();

        $this->folder = sys_get_temp_dir().'/openapi-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            array_map(unlink(...), glob($this->folder.'/*') ?: []);
            rmdir($this->folder);
        }

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->make(Repository::class)->set('database.connections.testing', self::postgres());
    }

    /**
     * Starts another process that sends one request and, when `$holdAt` is set, waits inside the
     * handler until `release()` is called.
     *
     * @param  array<string, mixed>  $call
     */
    private function other(array $call, ?string $holdAt = null): Process
    {
        $process = new Process(
            [PHP_BINARY, '-d', 'extension=pdo_pgsql', __DIR__.'/../Support/worker.php', (string) json_encode(['call' => $call, 'holdAt' => $holdAt, 'folder' => $this->folder])],
            timeout: 60,
        );
        $process->start();

        if ($holdAt !== null) {
            $this->waitFor(fn (): bool => is_file($this->folder.'/inside'), $process);
        }

        return $process;
    }

    private function waitFor(\Closure $condition, Process $process): void
    {
        $limit = microtime(true) + 30;

        while (! $condition()) {
            if (microtime(true) > $limit || ! $process->isRunning()) {
                self::fail('The other process did not get there: '.$process->getOutput().$process->getErrorOutput());
            }

            usleep(20_000);
            clearstatcache();
        }
    }

    private function release(): void
    {
        touch($this->folder.'/release');
    }

    /** @return array{status: int, replayed: bool, body: array<string, mixed>} */
    private function outcome(Process $process): array
    {
        $process->wait();
        $result = json_decode($process->getOutput(), true);
        $this->assertIsArray($result, $process->getOutput().$process->getErrorOutput());

        /** @var array{status: int, replayed: bool, body: array<string, mixed>} $result */
        return $result;
    }

    public function test_a_running_key_is_refused_at_once_and_replayed_afterwards(): void
    {
        $call = ['endpoint' => CreateBookEndpoint::class, 'body' => self::newBook(), 'key' => 'shared'];
        $holder = $this->other($call, holdAt: 'books.create');

        $started = microtime(true);
        $same = $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'shared');
        $different = $this->api()->call(CreateBookEndpoint::class, body: ['title' => 'Other'] + self::newBook(), idempotencyKey: 'shared');
        $waited = microtime(true) - $started;

        $same->assertStatus(409)->assertJsonPath('code', 'idempotency_in_progress')->assertHeader('Retry-After', '1');
        // Nothing can be compared while the first one runs.
        $different->assertStatus(409);
        $this->assertLessThan(5, $waited, 'The second request waited for the first one.');
        $this->assertTrue($holder->isRunning());
        $this->assertSame(0, DB::table('books')->count(), 'The change is not visible before the commit.');

        $this->release();
        $first = $this->outcome($holder);
        $this->assertSame(201, $first['status']);

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'shared')
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('id', $first['body']['id'] ?? null);
        $this->api()->call(CreateBookEndpoint::class, body: ['title' => 'Other'] + self::newBook(), idempotencyKey: 'shared')->assertStatus(422);
        $this->assertSame(1, DB::table('books')->count());
    }

    public function test_a_process_that_dies_leaves_nothing_and_frees_the_key(): void
    {
        $holder = $this->other(['endpoint' => CreateBookEndpoint::class, 'body' => self::newBook(), 'key' => 'crash'], holdAt: 'books.create');
        $holder->stop(0);

        $limit = microtime(true) + 10;

        // PostgreSQL notices the closed connection shortly after the process is gone.
        while (true) {
            $response = $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'crash');

            if ($response->getStatusCode() !== 409 || microtime(true) > $limit) {
                break;
            }

            usleep(100_000);
        }

        $response->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(1, DB::table('books')->count());
    }

    public function test_requests_started_together_act_once(): void
    {
        $this->book();
        $call = ['endpoint' => LendBookEndpoint::class, 'params' => ['book_id' => 'bok_1'], 'body' => ['member_id' => 'm', 'days' => 1], 'key' => 'race'];
        $processes = [$this->other($call), $this->other($call), $this->other($call)];
        $statuses = array_map(fn (Process $process): int => $this->outcome($process)['status'], $processes);

        $this->assertSame([], array_values(array_diff($statuses, [201, 409])));
        $this->assertContains(201, $statuses);
        $this->assertSame(1, DB::table('loans')->count());
    }

    public function test_an_edit_that_lost_the_race_gets_412(): void
    {
        $this->book();
        $holder = $this->other(['endpoint' => EditBookEndpoint::class, 'params' => ['book_id' => 'bok_1'], 'body' => ['title' => 'Mine'], 'ifMatch' => '"r1"'], holdAt: 'books.edit');

        $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['title' => 'Theirs'], ifMatch: '"r1"')->assertOk();
        $this->release();
        $loser = $this->outcome($holder);

        $this->assertSame(412, $loser['status']);
        $this->assertSame(['current_revision' => 2], $loser['body']['details'] ?? null);
        $this->assertSame('Theirs', DB::table('books')->value('title'));
    }
}
