<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Client;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Padosoft\OpenApi\Client\ApprovalRequired;
use Padosoft\OpenApi\Client\CallOptions;
use Padosoft\OpenApi\Client\ClientEndpoint;
use Padosoft\OpenApi\Client\Connection;
use Padosoft\OpenApi\Client\ConnectionError;
use Padosoft\OpenApi\Client\GenericApiError;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\CreateBook\CreateBookBody;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\EditBook\EditBookBody;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\EditBook\EditBookParams;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\Errors\BookAlreadyLent;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\GetBook\GetBookParams;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\LendBook\LendBookBody;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\LendBook\LendBookHeaders;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\LendBook\LendBookParams;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Schemas\Author;
use PHPUnit\Framework\Attributes\DataProvider;

final class CallsTest extends ClientTestCase
{
    public function test_input_is_written_and_the_answer_is_typed(): void
    {
        Http::fake(['*' => Http::response(self::book() + ['added_later' => true], 201, ['ETag' => '"r1"'])]);

        $result = $this->library($this->connection(fn (): string => 'secret'))->books->create(
            new CreateBookBody('Baudolino', '9780306406157', [new Author('Umberto Eco', null)], labels: []),
        );

        $this->assertSame('Baudolino', $result->data->title);
        $this->assertSame('Umberto Eco', $result->data->authors[0]->name);
        $this->assertTrue($result->data->status->is('available'));
        $this->assertSame([201, '"r1"'], [$result->status, $result->etag()]);

        [$request] = $this->sent();
        $this->assertSame(self::BASE.'/books', $request->url());
        $this->assertSame('{"title":"Baudolino","isbn":"9780306406157","authors":[{"name":"Umberto Eco","born":null}],"labels":{}}', $request->body());
        $this->assertSame(['Bearer secret'], $request->header('authorization'));
        $this->assertSame(['application/json'], $request->header('Content-Type'));
        $this->assertMatchesRegularExpression('/^"[0-9a-f-]{36}"$/', self::header($request, 'idempotency-key'));
    }

    public function test_a_change_sends_if_match_and_a_merge_patch(): void
    {
        Http::fake(['*' => Http::response(self::book())]);

        $this->library()->books->edit(new EditBookParams('bok_1'), new EditBookBody(subtitle: null), '"r1"');

        [$request] = $this->sent();
        $this->assertSame(['"r1"'], $request->header('if-match'));
        $this->assertSame(['application/merge-patch+json'], $request->header('Content-Type'));
        $this->assertSame('{"subtitle":null}', $request->body());
    }

    public function test_one_idempotency_key_is_kept_over_the_retries_and_a_new_call_gets_another(): void
    {
        Http::fakeSequence()->push(null, 503)->push(self::book(), 201)->push(self::book(), 201);
        $books = $this->library()->books;
        $body = new CreateBookBody('a', '9780306406157', []);

        $books->create($body);
        $books->create($body);

        $keys = array_map(fn (Request $request): string => self::header($request, 'idempotency-key'), $this->sent());
        $this->assertCount(3, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertNotSame($keys[1], $keys[2]);
        $this->assertCount(1, $this->waits);
        $this->assertLessThanOrEqual(300, $this->waits[0]);
    }

    public function test_a_key_of_the_caller_is_quoted(): void
    {
        Http::fake(['*' => Http::response(self::book(), 201)]);

        $this->library()->books->create(new CreateBookBody('a', 'b', []), new CallOptions(idempotencyKey: 'order "7"'));

        $this->assertSame(['"order \"7\""'], $this->sent()[0]->header('idempotency-key'));
    }

    public function test_a_key_is_refused_where_the_endpoint_takes_none(): void
    {
        // The key would make a POST look safe to repeat, and the server would do it twice.
        try {
            $this->connection()->call(new ClientEndpoint('pay.charge', 'POST', '/charge'), options: new CallOptions(idempotencyKey: 'k1'));
            $this->fail('No error.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('pay.charge', $error->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_key_header_does_not_make_an_endpoint_repeatable(): void
    {
        Http::fake(['*' => Http::response(self::problem('x', 502), 502)]);

        try {
            $this->connection()->call(new ClientEndpoint('pay.charge', 'POST', '/charge'), options: new CallOptions(['Idempotency-Key' => '"k1"']));
            $this->fail('No error.');
        } catch (GenericApiError $error) {
            $this->assertSame(502, $error->status);
        }

        Http::assertSentCount(1);
    }

    public function test_retry_after_is_obeyed_and_a_wait_past_the_time_limit_is_not_started(): void
    {
        Http::fakeSequence()
            ->push(self::problem('rate_limited', 429), 429, ['Retry-After' => '7'])
            ->push(self::book())
            ->push(self::problem('rate_limited', 429), 429, ['Retry-After' => '60']);
        $books = $this->library()->books;

        $books->get(new GetBookParams('bok_1'));
        $this->assertSame([7000], $this->waits);

        try {
            $books->get(new GetBookParams('bok_1'));
            $this->fail('No error.');
        } catch (GenericApiError $error) {
            $this->assertTrue($error->is('rate_limited'));
            $this->assertSame('2026-12-27 10:01:07', $error->retryAfter?->format('Y-m-d H:i:s'));
        }

        $this->assertSame([7000], $this->waits);
    }

    /** @return iterable<string, array{string, array<string, string>, int, string, int}> */
    public static function retries(): iterable
    {
        yield 'GET on 503' => ['GET', [], 503, 'x', 3];
        yield 'PUT on 408' => ['PUT', [], 408, 'x', 3];
        yield 'DELETE on 502' => ['DELETE', [], 502, 'x', 3];
        yield 'POST without a key' => ['POST', [], 503, 'x', 1];
        yield 'POST without a key on 429' => ['POST', [], 429, 'x', 1];
        yield 'POST with a key' => ['POST', ['idempotency-key' => '"k"'], 504, 'x', 3];
        yield 'PATCH on 503' => ['PATCH', [], 503, 'x', 1];
        yield 'PATCH on 429' => ['PATCH', [], 429, 'x', 3];
        yield 'with If-Match on 503' => ['DELETE', ['if-match' => '"r1"'], 503, 'x', 1];
        yield 'with If-Match on 429' => ['DELETE', ['if-match' => '"r1"'], 429, 'x', 3];
        yield 'a key in progress' => ['POST', ['idempotency-key' => '"k"'], 409, 'idempotency_in_progress', 3];
        yield 'another conflict' => ['POST', ['idempotency-key' => '"k"'], 409, 'x', 1];
        yield 'a 500' => ['GET', [], 500, 'x', 1];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('retries')]
    public function test_only_what_cannot_repeat_the_work_is_retried(string $method, array $headers, int $status, string $code, int $tries): void
    {
        Http::fake(['*' => Http::response(self::problem($code, $status), $status)]);

        try {
            $endpoint = new ClientEndpoint('a.b', $method, '/a', idempotent: isset($headers['idempotency-key']));
            $this->connection()->call($endpoint, options: new CallOptions($headers));
            $this->fail('No error.');
        } catch (GenericApiError $error) {
            $this->assertSame($status, $error->status);
        }

        Http::assertSentCount($tries);
    }

    public function test_a_lost_connection_is_retried_only_when_safe(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 52: Empty reply')]);

        foreach (['GET' => 3, 'PATCH' => 4] as $method => $total) {
            try {
                $this->connection()->call(new ClientEndpoint('a.b', $method, '/a'));
                $this->fail('No error.');
            } catch (ConnectionError $error) {
                $this->assertSame(ConnectionError::NETWORK, $error->reason);
            }

            Http::assertSentCount($total);
        }
    }

    public function test_after_a_401_the_token_is_refreshed_once(): void
    {
        $token = 'old';
        $refreshed = 0;
        $connection = $this->connection(
            function () use (&$token): string {
                return $token;
            },
            function () use (&$token, &$refreshed): void {
                $token = 'new';
                $refreshed++;
            },
        );
        Http::fake(['*' => Http::response(self::problem('unauthorized', 401), 401)]);

        try {
            $this->library($connection)->books->get(new GetBookParams('bok_1'));
            $this->fail('No error.');
        } catch (GenericApiError $error) {
            $this->assertSame('unauthorized', $error->errorCode);
        }

        $this->assertSame(1, $refreshed);
        $this->assertSame(['Bearer old', 'Bearer new'], array_map(fn (Request $request): string => self::header($request, 'authorization'), $this->sent()));
    }

    public function test_step_up_is_reported_and_never_retried(): void
    {
        $seen = null;
        $connection = $this->connection(
            fn (): string => 't',
            fn () => $this->fail('Refreshed.'),
            function (mixed $error) use (&$seen): void {
                $seen = $error;
            },
        );
        Http::fake(['*' => Http::response(self::problem('step_up_required', 401), 401)]);

        try {
            $this->library($connection)->books->get(new GetBookParams('bok_1'));
            $this->fail('No error.');
        } catch (GenericApiError $error) {
            $this->assertSame($error, $seen);
        }

        Http::assertSentCount(1);
    }

    public function test_a_declared_error_has_typed_details(): void
    {
        Http::fake(['*' => Http::response(self::problem('book_already_lent', 409, ['due_on' => '2027-01-10']), 409)]);

        try {
            $this->library()->books->lend(new LendBookParams('bok_1'), new LendBookBody('mem_1', 3), new LendBookHeaders(2));
            $this->fail('No error.');
        } catch (BookAlreadyLent $error) {
            $this->assertSame('2027-01-10', $error->details->dueOn);
            $this->assertSame('books.lend', $error->endpointId);
            $this->assertSame(409, $error->status);
        }

        $this->assertSame(['2'], $this->sent()[0]->header('x-library-branch'));
    }

    public function test_wrong_details_and_new_codes_still_arrive(): void
    {
        Http::fakeSequence()
            ->push(self::problem('book_already_lent', 409, 'soon'), 409)
            ->push(self::problem('added_tomorrow', 418), 418)
            ->push(self::problem('validation_failed', 422) + ['issues' => [['pointer' => '/body/days', 'code' => 'too_big', 'message' => 'Too big.']]], 422)
            ->push('<html>', 502);
        $lend = fn () => $this->library()->books->lend(new LendBookParams('bok_1'), new LendBookBody('m', 3));

        foreach (['book_already_lent', 'added_tomorrow', 'validation_failed'] as $code) {
            try {
                $lend();
                $this->fail('No error.');
            } catch (GenericApiError $error) {
                $this->assertSame($code, $error->errorCode);
                $this->assertSame($code === 'validation_failed' ? 1 : 0, count($error->issues()));
            }
        }

        $this->expectException(ConnectionError::class);
        $this->expectExceptionMessage('unexpectedAnswer. Status 502.');
        $this->connection()->call(new ClientEndpoint('a.b', 'POST', '/a'));
    }

    public function test_a_value_of_another_type_is_an_unexpected_answer(): void
    {
        Http::fake(['*' => Http::response(['revision' => 'one'] + self::book())]);

        $this->expectException(ConnectionError::class);
        $this->expectExceptionMessage('unexpectedAnswer');
        $this->library()->books->get(new GetBookParams('bok_1'));
    }

    public function test_a_proposal_is_not_the_data(): void
    {
        Http::fake(['*' => Http::response(['object' => 'proposal', 'id' => 'prp_1', 'status' => 'pending', 'description' => 'Add'], 202, ['Location' => '/v1/proposals/prp_1'])]);

        try {
            $this->library()->books->create(new CreateBookBody('a', 'b', []));
            $this->fail('No error.');
        } catch (ApprovalRequired $required) {
            $this->assertSame('prp_1', $required->proposal->id);
            $this->assertSame('/v1/proposals/prp_1', $required->location);
        }
    }

    public function test_redirects_are_not_followed(): void
    {
        Http::fake(['*' => Http::response(null, 302, ['Location' => 'https://elsewhere.example/'])]);

        try {
            $this->library($this->connection(fn (): string => 'secret'))->books->get(new GetBookParams('bok_1'));
            $this->fail('No error.');
        } catch (ConnectionError $error) {
            $this->assertStringContainsString('Status 302', $error->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_path_parameters_cannot_reach_another_endpoint(): void
    {
        Http::fake(['*' => Http::response(self::book())]);
        $this->library()->books->get(new GetBookParams('a/b?c'));
        $this->assertSame(self::BASE.'/books/a%2Fb%3Fc', $this->sent()[0]->url());

        $this->expectException(InvalidArgumentException::class);
        $this->library()->books->get(new GetBookParams('..'));
    }

    public function test_the_base_url_carries_no_credentials(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Connection('https://user:secret@api.example/v1');
    }
}
