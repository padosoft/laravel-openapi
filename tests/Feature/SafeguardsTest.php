<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Padosoft\OpenApi\Contracts\ActionPolicy;
use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Contracts\SubjectResolver;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\CursorPagination;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Definition\IdempotencyMode;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Policy\Action;
use Padosoft\OpenApi\Policy\PolicyDecision;
use Padosoft\OpenApi\Policy\Risk;
use Padosoft\OpenApi\Policy\Subject;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Testing\FakeProposalGateway;
use Padosoft\OpenApi\Tests\Fixtures\Extra\VariantEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksEndpoint;
use Padosoft\OpenApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * One test for each safeguard of a request that nothing else would miss: each of them was taken
 * out of a copy of the package, and the other tests still passed.
 */
final class SafeguardsTest extends TestCase
{
    public function test_each_key_is_its_own_request(): void
    {
        $this->create('one')->assertCreated();
        $this->create('two')->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(2, DB::table('books')->count());
    }

    public function test_tenants_do_not_share_keys(): void
    {
        $this->application()->bind(TenantResolver::class, fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(Request $request, Actor $actor, Endpoint $endpoint): Tenant
            {
                return new Tenant((string) $request->headers->get('X-Org'));
            }
        });

        $this->create('same', headers: ['X-Org' => 'a'])->assertCreated();
        $this->create('same', headers: ['X-Org' => 'b'])->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(2, DB::table('books')->count());
    }

    public function test_a_person_and_a_service_with_one_id_do_not_share_keys(): void
    {
        $this->create('same')->assertCreated();
        $this->create('same', new Actor('usr_1', ActorKind::Service, self::SCOPES))->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
        $this->assertSame(2, DB::table('books')->count());
    }

    public function test_an_agent_does_not_share_keys_between_the_people_it_acts_for(): void
    {
        $gateway = $this->gateway();

        foreach (['usr_1', 'usr_2'] as $person) {
            $this->create('same', new Actor('agt_1', ActorKind::Agent, self::SCOPES, onBehalfOf: $person))
                ->assertStatus(202)->assertHeaderMissing('Idempotency-Replayed');
        }

        $this->assertCount(2, $gateway->requests);
    }

    public function test_another_query_is_another_request(): void
    {
        $this->variant(CreateBookEndpoint::class, ['querySchema' => 'books.list.query.json']);

        $this->callVariant(query: ['limit' => 1], body: self::newBook(), idempotencyKey: 'same')->assertCreated();
        $this->callVariant(query: ['limit' => 2], body: self::newBook(), idempotencyKey: 'same')
            ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    }

    public function test_another_if_match_is_another_request(): void
    {
        $this->book();
        $this->variant(EditBookEndpoint::class, ['idempotency' => IdempotencyMode::Optional]);
        $send = fn (string $ifMatch): TestResponse => $this->callVariant(['book_id' => 'bok_1'], body: ['title' => 'New'], ifMatch: $ifMatch, idempotencyKey: 'same');

        $send('"r1"')->assertOk();
        $send('"r9"')->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    }

    public function test_a_handler_that_leaves_a_transaction_open_saves_nothing(): void
    {
        $this->probe()->hook = fn () => DB::beginTransaction();

        $this->create('open')->assertStatus(500);
        $this->assertSame([0, 0, 0], [DB::transactionLevel(), DB::table('books')->count(), DB::table('openapi_idempotency_keys')->count()]);
    }

    /** @return array<array-key, array{int}> */
    public static function passing(): array
    {
        return ['401' => [401], '403' => [403], '408' => [408], '425' => [425], '429' => [429], '503' => [503]];
    }

    #[DataProvider('passing')]
    public function test_a_failure_that_may_pass_is_not_remembered(int $status): void
    {
        $this->probe()->hook = fn () => throw new HttpException($status);
        $this->create('again')->assertStatus($status);

        $this->probe()->hook = null;
        $this->create('again')->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
    }

    public function test_a_public_endpoint_that_declares_scopes_is_not_served(): void
    {
        // Its handler asks nothing about the caller, so only the check itself can refuse.
        $this->variant(GetStatusEndpoint::class, ['access' => Access::Public, 'scopes' => ['books:read']]);

        $this->callVariant()->assertStatus(500);
    }

    public function test_every_scope_is_needed(): void
    {
        $this->variant(ListBooksEndpoint::class, ['scopes' => ['books:read', 'books:write']]);

        $this->callVariant(actor: self::person(['books:read']))->assertForbidden();
        $this->callVariant(actor: self::person(['books:read', 'books:write']))->assertOk();
    }

    public function test_the_policy_learns_the_risk_of_the_record(): void
    {
        config(['openapi.subjects.book' => RiskyBooks::class]);
        $policy = new class implements ActionPolicy
        {
            public ?Risk $risk = null;

            public function decide(Actor $actor, Action $action): PolicyDecision
            {
                $this->risk = $action->risk;

                return PolicyDecision::deny('test');
            }
        };
        $this->application()->instance(ActionPolicy::class, $policy);

        $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertForbidden();
        $this->assertSame(Risk::High, $policy->risk);
    }

    public function test_a_proposal_carries_the_key_of_the_request(): void
    {
        $gateway = $this->gateway();

        $this->create('proposed', self::agent())->assertStatus(202);
        $this->assertSame('proposed', $gateway->requests[0]->idempotencyKey);
    }

    public function test_a_declared_length_over_the_limit_is_refused_before_the_body_is_read(): void
    {
        $this->api();
        $this->call('POST', '/v1/books', [], [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '2000000'], '{}')
            ->assertStatus(413);
    }

    public function test_an_endpoint_can_set_its_own_size_limit(): void
    {
        $this->variant(CreateBookEndpoint::class, ['maxBodyBytes' => 10]);

        $this->callVariant(body: self::newBook())->assertStatus(413);
    }

    public function test_a_query_on_an_endpoint_without_one_is_refused(): void
    {
        $this->api();
        $response = $this->raw('POST', '/v1/books?isAdmin=1', (string) json_encode(self::newBook()));

        $response->assertStatus(422);
        $this->assertSame(['/query/isAdmin' => 'unknown_field'], $this->issues($response));
    }

    public function test_a_page_never_holds_more_than_the_endpoint_allows(): void
    {
        $this->book();
        $this->book('bok_2');
        $this->variant(ListBooksEndpoint::class, ['pagination' => new CursorPagination(cursorParameter: 'cursor', limitParameter: 'limit', nextField: 'next_cursor', defaultLimit: 1, maxLimit: 1)]);

        $this->callVariant(query: ['limit' => 2])->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_a_cursor_belongs_to_its_mount_point(): void
    {
        $this->book();
        $this->book('bok_2');
        Route::prefix('projects/{project}/v1')->group(__DIR__.'/../Fixtures/Generated/routes/books.php');
        $this->api();

        $next = $this->raw('GET', '/projects/alpha/v1/books?limit=1')->assertOk()->json('next_cursor');
        $this->assertIsString($next);

        $this->raw('GET', '/projects/alpha/v1/books?limit=1&cursor='.$next)->assertOk();
        $this->raw('GET', '/projects/beta/v1/books?limit=1&cursor='.$next)->assertStatus(422)->assertJsonPath('issues.0.code', 'invalid_cursor');
    }

    public function test_a_status_that_is_not_declared_is_a_fault(): void
    {
        $this->variant(CreateBookEndpoint::class, ['responses' => [200 => 'Book.json']]);

        $this->callVariant(body: self::newBook())->assertStatus(500);
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<*>
     */
    private function create(string $key, ?Actor $actor = null, array $headers = []): TestResponse
    {
        return $this->api($actor)->call(CreateBookEndpoint::class, body: self::newBook(), headers: $headers, idempotencyKey: $key);
    }

    private function gateway(): FakeProposalGateway
    {
        $gateway = new FakeProposalGateway;
        $this->application()->instance(ProposalGateway::class, $gateway);

        return $gateway;
    }

    /**
     * @param  class-string<EndpointDefinition>  $of
     * @param  array<string, mixed>  $changes
     */
    private function variant(string $of, array $changes): void
    {
        VariantEndpoint::change($of, $changes);
        Route::prefix('variant')->group(fn () => ApiRoutes::add(VariantEndpoint::class));
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, int>  $query
     * @return TestResponse<*>
     */
    private function callVariant(array $params = [], array $query = [], mixed $body = null, ?string $ifMatch = null, ?string $idempotencyKey = null, ?Actor $actor = null): TestResponse
    {
        return $this->api($actor)->call(VariantEndpoint::class, $params, $query, $body, ifMatch: $ifMatch, idempotencyKey: $idempotencyKey);
    }
}

final class RiskyBooks implements SubjectResolver
{
    public function resolve(string $id, Actor $actor, Tenant $tenant): Subject
    {
        return new Subject('book', $id, revision: 1, risk: Risk::High);
    }
}
