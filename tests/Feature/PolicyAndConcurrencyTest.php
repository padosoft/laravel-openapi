<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Contracts\ActionPolicy;
use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Policy\Action;
use Padosoft\OpenApi\Policy\PolicyDecision;
use Padosoft\OpenApi\Testing\FakeProposalGateway;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\DeleteBook\DeleteBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ImportBooks\ImportBooksEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksEndpoint;
use Padosoft\OpenApi\Tests\TestCase;

final class PolicyAndConcurrencyTest extends TestCase
{
    private function gateway(): FakeProposalGateway
    {
        $gateway = new FakeProposalGateway;
        $this->application()->instance(ProposalGateway::class, $gateway);

        return $gateway;
    }

    public function test_an_agent_write_becomes_a_proposal_and_changes_nothing(): void
    {
        $gateway = $this->gateway();
        $this->book();
        $agent = $this->api(self::agent());

        $create = $agent->call(CreateBookEndpoint::class, body: ['title' => "Il\npendolo"] + self::newBook());
        $lend = $agent->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: ['member_id' => 'mem_9', 'days' => 14]);
        $edit = $agent->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['title' => 'x'], ifMatch: '"r1"');

        foreach ([$create, $lend, $edit] as $response) {
            $response->assertStatus(202)->assertJsonPath('object', 'proposal')->assertJsonPath('status', 'pending');
        }

        $create->assertHeader('Location', '/proposals/prp_1')->assertJsonPath('description', 'Add the book Il pendolo to the library');
        $lend->assertJsonPath('description', 'Lend book bok_1 to member mem_9 for 14 days');
        $this->assertMatchesApi($create, CreateBookEndpoint::class);
        $this->assertSame([], $this->probe()->runs);
        $this->assertSame(1, DB::table('books')->count());
        $this->assertSame(0, DB::table('loans')->count());
        $this->assertSame('"r1"', $gateway->requests[2]->ifMatch);
        $this->assertSame('bok_1', $gateway->requests[2]->action->subject?->id);
    }

    public function test_what_is_wrong_is_refused_before_a_person_is_asked(): void
    {
        $gateway = $this->gateway();
        $this->book(revision: 2);
        $agent = $this->api(self::agent());

        $agent->call(CreateBookEndpoint::class, body: ['title' => ''] + self::newBook())->assertStatus(422);
        $agent->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['title' => 'x'], ifMatch: '"r1"')->assertStatus(412);
        $this->assertSame([], $gateway->requests);
    }

    public function test_agents_read_freely_and_are_refused_on_closed_endpoints(): void
    {
        $this->book();
        $agent = $this->api(self::agent());

        $agent->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertOk();
        $agent->call(DeleteBookEndpoint::class, ['book_id' => 'bok_1'], ifMatch: '"r1"')->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->api(new Actor('sys', ActorKind::System, self::SCOPES))->call(ImportBooksEndpoint::class, body: ['url' => 'https://example.org/a'])->assertForbidden();
    }

    public function test_without_a_gateway_an_action_that_needs_a_person_is_refused(): void
    {
        $this->api(self::agent())->call(CreateBookEndpoint::class, body: self::newBook())->assertForbidden();
        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_the_application_can_deny_without_saying_why(): void
    {
        $this->application()->instance(ActionPolicy::class, new class implements ActionPolicy
        {
            public function decide(Actor $actor, Action $action): PolicyDecision
            {
                return PolicyDecision::deny('secret-rule-7');
            }
        });

        $response = $this->api()->call(ListBooksEndpoint::class);
        $response->assertForbidden();
        $this->assertStringNotContainsString('secret-rule-7', (string) $response->getContent());
    }

    public function test_if_match(): void
    {
        $this->book(revision: 7);
        $edit = fn (?string $ifMatch) => $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['title' => 'x'], ifMatch: $ifMatch);

        $edit(null)->assertStatus(428)->assertJsonPath('code', 'precondition_required');
        $edit('"r6"')->assertStatus(412)->assertJsonPath('details.current_revision', 7);
        // A weak tag never matches in If-Match.
        $edit('W/"r7"')->assertStatus(412);
        $edit('r7')->assertStatus(422);
        $edit('"r1", "r7"')->assertOk()->assertHeader('ETag', '"r8"');
        $edit('*')->assertOk()->assertHeader('ETag', '"r9"');
    }

    public function test_the_handler_guards_against_a_change_in_between(): void
    {
        $this->book();
        $this->probe()->hook = function (): void {
            DB::table('books')->update(['revision' => 5]);
        };

        $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['title' => 'x'], ifMatch: '"r1"')
            ->assertStatus(412)->assertJsonPath('details.current_revision', 5);
    }
}
