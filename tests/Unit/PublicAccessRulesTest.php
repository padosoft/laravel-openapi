<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Agent;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\IdempotencyMode;
use Padosoft\OpenApi\Definition\SubjectRef;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\LibraryApi;
use PHPUnit\Framework\TestCase;

final class PublicAccessRulesTest extends TestCase
{
    public function test_an_endpoint_needs_sign_in_unless_it_says_otherwise(): void
    {
        $this->assertSame(Access::SignedIn, (new Endpoint(LibraryApi::class, 'books.status', 'GET', '/books/status', GetStatusHandler::class, GetStatusInput::class, Agent::read()))->access);
    }

    public function test_what_public_access_excludes(): void
    {
        $this->assertSame([], $this->endpoint(Access::Public)->accessViolations());
        $this->assertSame([], $this->endpoint(Access::Public, method: 'POST', agent: Agent::closed('For people.'))->accessViolations());

        foreach ([
            'scopes' => fn (Access $access): Endpoint => $this->endpoint($access, scopes: ['books:read']),
            'actors' => fn (Access $access): Endpoint => $this->endpoint($access, actors: [ActorKind::Person]),
            'idempotency' => fn (Access $access): Endpoint => $this->endpoint($access, idempotency: IdempotencyMode::Optional),
            'agent writes' => fn (Access $access): Endpoint => $this->endpoint($access, agent: Agent::write('Do it')),
            'agent proposals' => fn (Access $access): Endpoint => $this->endpoint($access, agent: Agent::propose()),
            'a subject' => fn (Access $access): Endpoint => $this->endpoint($access, subject: new SubjectRef('book', 'book_id')),
            'If-Match' => fn (Access $access): Endpoint => $this->endpoint($access, ifMatch: true),
        ] as $name => $endpoint) {
            $this->assertCount(1, $endpoint(Access::Public)->accessViolations(), $name);
            $this->assertSame([], $endpoint(Access::SignedIn)->accessViolations(), "$name is fine with sign-in");
        }
    }

    /**
     * @param  list<string>  $scopes
     * @param  ?list<ActorKind>  $actors
     */
    private function endpoint(
        Access $access,
        string $method = 'GET',
        ?Agent $agent = null,
        array $scopes = [],
        ?array $actors = null,
        IdempotencyMode $idempotency = IdempotencyMode::None,
        ?SubjectRef $subject = null,
        bool $ifMatch = false,
    ): Endpoint {
        return new Endpoint(
            api: LibraryApi::class,
            id: 'books.status',
            method: $method,
            path: '/books/status',
            handler: GetStatusHandler::class,
            input: GetStatusInput::class,
            agent: $agent ?? Agent::read(),
            scopes: $scopes,
            actors: $actors,
            idempotency: $idempotency,
            ifMatch: $ifMatch,
            subject: $subject,
            access: $access,
        );
    }
}
