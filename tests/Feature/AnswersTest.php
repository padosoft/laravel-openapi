<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Http\PublicRequestContext;
use Padosoft\OpenApi\Idempotency\Fingerprint;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Pagination\CursorCodec;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Tests\Fixtures\Extra\DeprecatedEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Extra\NothingHandler;
use Padosoft\OpenApi\Tests\Fixtures\Extra\NothingInput;
use Padosoft\OpenApi\Tests\Fixtures\Extra\NothingReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ImportBooks\ImportBooksEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\LibraryApi;
use Padosoft\OpenApi\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

final class AnswersTest extends TestCase
{
    public function test_cursor_pages(): void
    {
        foreach (['bok_1', 'bok_2', 'bok_3'] as $id) {
            $this->book($id);
        }

        $first = $this->api()->call(ListBooksEndpoint::class, query: ['limit' => 2, 'status' => ['available']]);
        $first->assertOk()->assertJsonCount(2, 'items');
        $this->assertMatchesApi($first);
        $cursor = $first->json('next_cursor');
        $this->assertIsString($cursor);
        $this->assertSame('</v1/books?limit=2&status=available&cursor='.$cursor.'>; rel="next"', $first->headers->get('Link'));

        $second = $this->api()->call(ListBooksEndpoint::class, query: ['status' => ['available'], 'cursor' => $cursor]);
        $second->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', 'bok_3')
            ->assertJsonPath('next_cursor', null)->assertHeaderMissing('Link');

        foreach ([
            'cursor_filters_changed' => [['status' => ['lent'], 'cursor' => $cursor], ['cursor' => $cursor]],
            'invalid_cursor' => [['status' => ['available'], 'cursor' => $cursor.'x'], ['status' => ['available'], 'cursor' => 'nonsense']],
        ] as $code => $queries) {
            foreach ($queries as $query) {
                $response = $this->api()->call(ListBooksEndpoint::class, query: $query);
                $response->assertStatus(422);
                $this->assertSame(['/query/cursor' => $code], $this->issues($response));
            }
        }
    }

    public function test_a_cursor_belongs_to_one_tenant(): void
    {
        $this->book('bok_1');
        $this->book('bok_2');
        $cursor = $this->api()->call(ListBooksEndpoint::class, query: ['limit' => 1])->json('next_cursor');
        $this->assertIsString($cursor);

        $this->application()->instance(TenantResolver::class, new class implements TenantResolver
        {
            public function resolve(Request $request, Actor $actor, Endpoint $endpoint): Tenant
            {
                return new Tenant('other');
            }
        });

        $response = $this->api()->call(ListBooksEndpoint::class, query: ['cursor' => $cursor]);
        $this->assertSame(['/query/cursor' => 'invalid_cursor'], $this->issues($response));
    }

    public function test_a_cursor_belongs_to_one_list(): void
    {
        $codec = $this->application()->make(CursorCodec::class);
        $list = fn (string $id): string => Fingerprint::of([LibraryApi::class, $id, 'default', ['v1/books', new \stdClass], new \stdClass]);
        $filters = Fingerprint::of(new \stdClass);
        $cursor = fn (string $scope): string => $codec->encode(['id' => 'bok_1'], $scope, $filters);

        $response = $this->api()->call(ListBooksEndpoint::class, query: ['cursor' => $cursor($list('books.other'))]);
        $this->assertSame(['/query/cursor' => 'invalid_cursor'], $this->issues($response));
        $this->api()->call(ListBooksEndpoint::class, query: ['cursor' => $cursor($list('books.list'))])->assertOk();
    }

    public function test_an_unknown_tenant_is_not_found(): void
    {
        $this->application()->instance(TenantResolver::class, new class implements TenantResolver
        {
            public function resolve(Request $request, Actor $actor, Endpoint $endpoint): ?Tenant
            {
                return null;
            }
        });

        $this->api()->call(ListBooksEndpoint::class)->assertNotFound();
    }

    public function test_a_deprecation_can_link_to_more(): void
    {
        Route::prefix('extra')->group(fn () => ApiRoutes::add(DeprecatedEndpoint::class));
        $this->application()->bind(NothingHandler::class, fn () => new class implements NothingHandler
        {
            public function handle(NothingInput $input, PublicRequestContext $context): NothingReply
            {
                return new NothingReply;
            }
        });

        $this->api()->call(DeprecatedEndpoint::class)->assertNoContent()
            ->assertHeader('Deprecation', '@1780272000')->assertHeader('Link', '<https://example.org/changes>; rel="deprecation"')
            ->assertHeaderMissing('Sunset');
    }

    public function test_operations_and_deprecation(): void
    {
        $response = $this->api()->call(ImportBooksEndpoint::class, body: ['url' => 'https://example.org/books.xml', 'format' => 'new-format']);

        $response->assertStatus(202)->assertHeader('Location', '/v1/operations/op_1')->assertHeader('Retry-After', '2')
            ->assertHeader('Deprecation', '@1780272000')->assertHeader('Sunset', 'Tue, 01 Jun 2027 00:00:00 GMT')
            ->assertHeaderMissing('Link')
            ->assertJsonPath('object', 'operation')->assertJsonPath('status', 'queued')
            ->assertJsonPath('progress', ['percent' => null, 'stage' => 'queued'])->assertJsonPath('created_at', '2026-12-27T10:00:00Z');
        $this->assertSame(['imported' => 0], $response->json('result'));
        $this->assertMatchesApi($response);

        // Errors of a deprecated endpoint say so too.
        $this->api()->call(ImportBooksEndpoint::class, body: [])->assertStatus(422)->assertHeader('Deprecation', '@1780272000');
    }

    public function test_a_wrong_answer_is_an_error_outside_production(): void
    {
        $this->book(title: 'x');
        DB::table('books')->update(['published_on' => 'not a date']);

        $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertStatus(500)->assertJsonPath('code', 'internal_error');
    }

    public function test_in_production_a_wrong_answer_is_logged_and_sent(): void
    {
        $this->book();
        DB::table('books')->update(['published_on' => 'not a date']);
        $logger = new class extends AbstractLogger
        {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = (string) $message;
                }
            }
        };
        $this->application()->instance(LoggerInterface::class, $logger);
        config(['openapi.responses.validate' => 'sample', 'openapi.responses.sample_rate' => 1]);

        $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertOk()->assertJsonPath('published_on', 'not a date');
        $this->assertCount(1, $logger->errors);
    }

    public function test_assert_matches_api_notices_differences(): void
    {
        $this->book();
        $response = $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1']);

        $this->expectException(AssertionFailedError::class);
        $this->assertMatchesApi($response, CreateBookEndpoint::class);
    }

    public function test_no_state_is_carried_to_the_next_request(): void
    {
        $this->book();

        $first = $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1']);
        $denied = $this->api(self::person(scopes: []))->call(GetBookEndpoint::class, ['book_id' => 'bok_1']);
        $third = $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1']);

        $first->assertOk();
        $denied->assertForbidden();
        $third->assertOk();
        $this->assertNotSame($first->headers->get('X-Request-Id'), $third->headers->get('X-Request-Id'));
    }
}
