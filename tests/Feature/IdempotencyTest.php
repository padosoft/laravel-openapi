<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteOfApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Padosoft\OpenApi\Contracts\IdempotencyStore;
use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Idempotency\IdempotencyKey;
use Padosoft\OpenApi\Idempotency\IdempotentOutcome;
use Padosoft\OpenApi\Idempotency\InMemoryIdempotencyStore;
use Padosoft\OpenApi\Idempotency\StoredAnswer;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Problems\ApiProblem;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Testing\FakeProposalGateway;
use Padosoft\OpenApi\Tests\Fixtures\Extra\MirrorCreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books\CreateBook;
use Padosoft\OpenApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class IdempotencyTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'memory' => ['memory']];
    }

    private function useStore(string $store): void
    {
        if ($store === 'memory') {
            $this->application()->instance(IdempotencyStore::class, new InMemoryIdempotencyStore);
        }
    }

    #[DataProvider('stores')]
    public function test_a_repeat_gets_the_first_answer(string $store): void
    {
        $this->useStore($store);

        $first = $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'key-1');
        $second = $this->api()->call(CreateBookEndpoint::class, body: array_reverse(self::newBook()), idempotencyKey: 'key-1');

        $first->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $second->assertCreated()->assertHeader('Idempotency-Replayed', 'true')
            ->assertHeader('Location', (string) $first->headers->get('Location'))->assertHeader('ETag', '"r1"');
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(1, $this->probe()->runs['books.create']);
        $this->assertSame(1, DB::table('books')->count());
        $this->assertMatchesApi($second, CreateBookEndpoint::class);
    }

    #[DataProvider('stores')]
    public function test_the_same_key_with_another_request_is_refused(string $store): void
    {
        $this->useStore($store);

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'key-1')->assertCreated();
        $this->api()->call(CreateBookEndpoint::class, body: ['title' => 'Other'] + self::newBook(), idempotencyKey: 'key-1')
            ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    }

    #[DataProvider('stores')]
    public function test_a_key_that_is_running_is_refused(string $store): void
    {
        $this->useStore($store);

        // One connection is one PostgreSQL session, which may take its own lock again.
        if ($store === 'database' && DB::connection()->getDriverName() === 'pgsql') {
            self::markTestSkipped('PostgresTwoProcessTest covers this with two sessions.');
        }

        $inner = null;
        $this->probe()->hook = function () use (&$inner): void {
            $this->probe()->hook = null;
            $inner = $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'key-1');
        };

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'key-1');

        $this->assertNotNull($inner);
        $inner->assertStatus(409)->assertJsonPath('code', 'idempotency_in_progress')->assertHeader('Retry-After', '1');
    }

    public function test_the_key_belongs_to_the_tenant_actor_and_endpoint(): void
    {
        $this->book();
        $this->book('bok_2');

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'same')->assertCreated();
        $this->api(self::person(id: 'usr_2'))->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'same')->assertCreated();
        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: ['member_id' => 'm', 'days' => 1], idempotencyKey: 'same')->assertCreated();
        // The same key and body on another record is another request.
        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_2'], body: ['member_id' => 'm', 'days' => 1], idempotencyKey: 'same')->assertStatus(422);

        $this->assertSame(3, DB::table('openapi_idempotency_keys')->count());
    }

    public function test_quoted_and_plain_keys_are_the_same_key(): void
    {
        $this->api();
        $send = fn (string $header) => $this->call('POST', '/v1/books', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $header], (string) json_encode(self::newBook()));

        $send('"abc"')->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $send('abc')->assertCreated()->assertHeader('Idempotency-Replayed', 'true');

        foreach (['', '""', 'two words', '"open', str_repeat('a', 256)] as $header) {
            $this->assertSame(['/headers/Idempotency-Key' => 'invalid_format'], $this->issues($send($header)), $header);
        }

        $send(str_repeat('a', 255))->assertCreated();
    }

    public function test_a_refusal_of_the_handler_is_remembered_and_its_writes_are_undone(): void
    {
        $this->book();
        DB::table('books')->update(['status' => 'lent']);
        $body = ['member_id' => 'm', 'days' => 3];

        $first = $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: $body, idempotencyKey: 'lend');
        DB::table('books')->update(['status' => 'available']);
        $second = $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: $body, idempotencyKey: 'lend');

        $first->assertStatus(409)->assertJsonPath('code', 'book_already_lent')->assertJsonPath('details.due_on', '2027-01-10')
            ->assertJsonPath('resolution', 'Lend it again after it is returned.');
        $second->assertStatus(409)->assertHeader('Idempotency-Replayed', 'true')->assertHeader('Content-Type', 'application/problem+json');
        $this->assertSame($first->json(), $second->json());
        $this->assertSame(0, DB::table('loans')->count());
        $this->assertSame(1, $this->probe()->runs['books.lend']);
        $this->assertMatchesApi($first, LendBookEndpoint::class);
    }

    #[DataProvider('stores')]
    public function test_a_success_thrown_as_a_response_keeps_the_change(string $store): void
    {
        $this->useStore($store);
        $this->probe()->hook = fn () => throw new HttpResponseException(
            response('made', 201, ['Content-Type' => 'text/plain', 'X-Made' => 'yes'])->cookie('session', 'secret'),
        );

        $first = $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'thrown');
        $second = $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'thrown');

        $first->assertCreated()->assertSee('made')->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(1, DB::table('books')->count());
        $this->assertCount(1, $first->headers->getCookies());
        $second->assertCreated()->assertSee('made')->assertHeader('Idempotency-Replayed', 'true')
            ->assertHeader('X-Made', 'yes');
        // Versions of Symfony differ in how they write the charset.
        $this->assertEqualsIgnoringCase('text/plain; charset=utf-8', $second->headers->get('Content-Type'));
        // A cookie belongs to the answer it was made for.
        $this->assertSame([], $second->headers->getCookies());
        $this->assertSame(1, $this->probe()->runs['books.create']);
    }

    public function test_a_refusal_thrown_as_a_response_is_remembered_and_its_writes_are_undone(): void
    {
        $this->probe()->hook = fn () => throw new HttpResponseException(response('taken', 409));

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'thrown')->assertStatus(409);
        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'thrown')
            ->assertStatus(409)->assertSee('taken')->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_a_passing_failure_thrown_as_a_response_frees_the_key(): void
    {
        foreach ([429, 503] as $status) {
            $this->probe()->hook = fn () => throw new HttpResponseException(response('later', $status));

            $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'thrown')->assertStatus($status);
        }

        $this->assertSame(0, DB::table('books')->count());
        $this->assertSame(0, DB::table('openapi_idempotency_keys')->count());
    }

    #[DataProvider('stores')]
    public function test_two_apis_do_not_share_keys(string $store): void
    {
        $this->useStore($store);
        Route::prefix('mirror')->group(fn () => ApiRoutes::add(MirrorCreateBookEndpoint::class));

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'same')->assertCreated();
        $this->call('POST', '/mirror/books', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'same'], (string) json_encode(self::newBook()))
            ->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(2, DB::table('books')->count());
    }

    /** @return array<string, array{bool}> */
    public static function mounts(): array
    {
        return ['kept' => [false], 'removed by the middleware of the application' => [true]];
    }

    #[DataProvider('mounts')]
    public function test_a_parameter_of_the_mount_point_tells_requests_apart(bool $forget): void
    {
        $this->application()->instance(ForgetsProject::class, new ForgetsProject($forget));
        Route::prefix('projects/{project}/v1')->middleware([ForgetsProject::class])->group(__DIR__.'/../Fixtures/Generated/routes/books.php');
        $this->api();
        $send = fn (string $project) => $this->call('POST', "/projects/$project/v1/books", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'same'], (string) json_encode(self::newBook()));

        $send('alpha')->assertCreated();
        $send('beta')->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
        $send('alpha')->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    }

    public function test_server_rules_are_asked_after_the_key_and_their_refusals_are_not_remembered(): void
    {
        $this->application()->bind(CreateBookHandler::class, fn () => new class($this->application()->make(CreateBook::class)) implements CreateBookHandler
        {
            public function __construct(private readonly CreateBook $inner) {}

            public function isbnChecksum(CreateBookInput $input, RequestContext $context): array
            {
                return DB::table('books')->count() > 0 ? [new Issue('/body/isbn', 'taken', 'Already there.')] : [];
            }

            public function handle(CreateBookInput $input, RequestContext $context): CreateBookReply
            {
                return $this->inner->handle($input, $context);
            }
        });
        $create = fn (string $key) => $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: $key);

        $create('first')->assertCreated();
        $create('first')->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $create('second')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        DB::table('books')->delete();
        $create('second')->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
    }

    public function test_an_actor_whose_id_is_not_text_fails_instead_of_sharing_keys(): void
    {
        $this->api(new Actor("usr_\xff", ActorKind::Person, self::SCOPES))
            ->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'same')->assertStatus(500);

        $this->assertSame([0, 0], [DB::table('books')->count(), DB::table('openapi_idempotency_keys')->count()]);
    }

    public function test_a_failure_undoes_everything_and_frees_the_key(): void
    {
        $this->probe()->hook = fn () => throw new RuntimeException('crash');
        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'key-1')->assertStatus(500);

        $this->assertSame(0, DB::table('books')->count());
        $this->assertSame(0, DB::table('openapi_idempotency_keys')->count());
        $this->assertSame(0, DB::transactionLevel());

        $this->probe()->hook = null;
        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'key-1')->assertCreated();
        $this->assertSame(1, DB::table('books')->count());
    }

    public function test_the_record_and_the_change_are_saved_together(): void
    {
        DB::statement('drop table openapi_idempotency_keys');
        $this->api()->call(CreateBookEndpoint::class, body: self::newBook())->assertStatus(500);

        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_refusals_before_the_handler_are_not_remembered(): void
    {
        $body = ['member_id' => 'm', 'days' => 1];

        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: $body, idempotencyKey: 'early')->assertNotFound();
        $this->book();
        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: $body, idempotencyKey: 'early')->assertCreated();
    }

    public function test_an_agent_that_repeats_gets_the_same_proposal(): void
    {
        $gateway = new FakeProposalGateway;
        $this->application()->instance(ProposalGateway::class, $gateway);

        $first = $this->api(self::agent())->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'a');
        $second = $this->api(self::agent())->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'a');

        $first->assertStatus(202)->assertJsonPath('id', 'prp_1');
        $second->assertStatus(202)->assertJsonPath('id', 'prp_1')->assertHeader('Location', '/proposals/prp_1');
        $this->assertCount(1, $gateway->requests);
    }

    public function test_a_key_is_free_again_after_it_expires(): void
    {
        $this->api()->call(CreateBookEndpoint::class, body: self::newBook(), idempotencyKey: 'old')->assertCreated();
        Carbon::setTestNow(Carbon::now()->addDay()->addSecond());

        $this->api()->call(CreateBookEndpoint::class, body: ['title' => 'Other'] + self::newBook(), idempotencyKey: 'old')
            ->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(1, DB::table('openapi_idempotency_keys')->count());

        Carbon::setTestNow(Carbon::now()->addDays(2));
        $this->assertSame(0, Artisan::call('openapi:prune'));
        $this->assertSame(0, DB::table('openapi_idempotency_keys')->count());
        Carbon::setTestNow();
    }

    public function test_the_memory_store_expires_and_forgets_failed_work(): void
    {
        $store = new InMemoryIdempotencyStore(ttl: 60);
        $key = new IdempotencyKey('t', 'a', 'api', 'e', 'k');
        $work = fn (): IdempotentOutcome => new IdempotentOutcome(new StoredAnswer(200, [], 'x'));

        try {
            $store->execute($key, 'f', fn (): IdempotentOutcome => throw new RuntimeException);
        } catch (RuntimeException) {
        }

        $this->assertFalse($store->execute($key, 'f', $work)->replayed);
        $this->assertTrue($store->execute($key, 'f', $work)->replayed);
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->assertFalse($store->execute($key, 'g', $work)->replayed);
        Carbon::setTestNow();

        $this->expectException(ApiProblem::class);
        $store->execute($key, 'h', $work);
    }
}

/** Middleware of an application that takes the mount point's parameter for itself. */
final readonly class ForgetsProject
{
    public function __construct(private bool $forget) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $route = $request->route();

        if ($this->forget && $route instanceof RouteOfApp) {
            $route->forgetParameter('project');
        }

        return $next($request);
    }
}
