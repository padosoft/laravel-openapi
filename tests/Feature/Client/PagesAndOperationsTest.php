<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Client;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Padosoft\OpenApi\Client\ConnectionError;
use Padosoft\OpenApi\Client\GenericApiError;
use Padosoft\OpenApi\Client\OperationCancelled;
use Padosoft\OpenApi\Client\OperationFailed;
use Padosoft\OpenApi\Client\OperationState;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\ImportBooks\ImportBooksBody;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Books\ListBooks\ListBooksQuery;
use Padosoft\OpenApi\Tests\Feature\Client\Library\Schemas\Book;

final class PagesAndOperationsTest extends ClientTestCase
{
    public function test_items_of_every_page_are_read_lazily(): void
    {
        Http::fakeSequence()
            ->push(['items' => [self::book('bok_1')], 'next_cursor' => 'c2'])
            ->push(['items' => [self::book('bok_2')], 'next_cursor' => null]);
        $pages = $this->library()->books->list(new ListBooksQuery(limit: 1));

        Http::assertNothingSent();
        $this->assertSame(['bok_1', 'bok_2'], $pages->items()->map(fn (Book $book): string => $book->id)->all());
        $this->assertSame(
            [self::BASE.'/books?limit=1', self::BASE.'/books?limit=1&cursor=c2'],
            array_map(fn (Request $request): string => $request->url(), $this->sent()),
        );
    }

    public function test_a_repeated_cursor_stops_the_pages(): void
    {
        Http::fake(['*' => Http::response(['items' => [], 'next_cursor' => 'again'])]);

        $this->expectException(ConnectionError::class);
        $this->expectExceptionMessage('repeated the cursor "again"');
        $this->library()->books->list()->items()->all();
    }

    public function test_wait_follows_the_operation_with_the_server_s_delays_and_types_the_result(): void
    {
        Http::fakeSequence()
            ->push(self::operation('queued'), 202, ['Location' => '/v1/operations/op_1', 'Retry-After' => '3'])
            ->push(self::operation('running', 10))
            ->push(self::problem('unavailable', 503), 503, ['Retry-After' => '9'])
            ->push(self::operation('running', 10), 200, ['Retry-After' => '0'])
            ->push(self::operation('succeeded', 100, ['imported' => 2]));
        $seen = [];

        $result = $this->library($this->connection(fn (): string => 'secret'))->books
            ->import(new ImportBooksBody('https://files.example/books.csv'))
            ->wait(function (OperationState $state) use (&$seen): void {
                $seen[] = $state->status;
            });

        $this->assertSame(2, $result->imported);
        $this->assertSame(['queued', 'running', 'succeeded'], $seen);
        $this->assertSame([3000, 3000, 9000, 1000], $this->waits);
        $this->assertSame('https://api.example/v1/operations/op_1', $this->sent()[1]->url());
        $this->assertSame(['Bearer secret'], $this->sent()[1]->header('authorization'));
        $this->assertSame([], $this->sent()[1]->header('idempotency-key'));
    }

    public function test_wait_stops_at_its_time_limit(): void
    {
        Http::fakeSequence()
            ->push(self::operation('queued'), 202, ['Location' => '/v1/operations/op_1'])
            ->whenEmpty(Http::response(self::operation('running')));

        try {
            $this->library()->books->import(new ImportBooksBody('https://files.example/books.csv'))->wait(timeout: 7);
            $this->fail('No error.');
        } catch (ConnectionError $error) {
            $this->assertSame(ConnectionError::TIMEOUT, $error->reason);
        }

        $this->assertSame([2000, 2000, 2000], $this->waits);
    }

    public function test_failure_and_cancellation_are_thrown(): void
    {
        Http::fakeSequence()
            ->push(self::operation('failed', error: self::problem('import_refused', 422)), 202, ['Location' => '/v1/operations/op_1'])
            ->push(self::operation('cancelled'), 202, ['Location' => '/v1/operations/op_1']);
        $books = $this->library()->books;

        try {
            $books->import(new ImportBooksBody('https://files.example/books.csv'))->wait();
            $this->fail('No error.');
        } catch (OperationFailed $failed) {
            $this->assertTrue($failed->is('import_refused'));
            $this->assertSame(422, $failed->status);
            $this->assertSame('op_1', $failed->operation->id);
        }

        $this->expectException(OperationCancelled::class);
        $books->import(new ImportBooksBody('https://files.example/books.csv'))->wait();
    }

    public function test_credentials_do_not_follow_a_location_to_another_origin(): void
    {
        foreach (['https://elsewhere.example/v1/operations/op_1', '//elsewhere.example/op', 'http://api.example/v1/op', 'https://api.example:8443/op', 'https://me@api.example/op'] as $location) {
            Http::fake(['*' => Http::response(self::operation('queued'), 202, ['Location' => $location])]);

            try {
                $this->library($this->connection(fn (): string => 'secret'))->books->import(new ImportBooksBody('https://files.example/books.csv'))->wait();
                $this->fail("Followed $location.");
            } catch (ConnectionError $error) {
                $this->assertStringContainsString('off the API', $error->getMessage());
            }
        }

        foreach ($this->sent() as $request) {
            $this->assertSame(self::BASE.'/books/imports', $request->url());
        }
    }

    public function test_the_same_failure_five_times_ends_the_wait(): void
    {
        Http::fakeSequence()
            ->push(self::operation('queued'), 202, ['Location' => '/v1/operations/op_1'])
            ->whenEmpty(Http::response(self::problem('unavailable', 503), 503));

        try {
            $this->library()->books->import(new ImportBooksBody('https://files.example/books.csv'))->wait();
            $this->fail('No error.');
        } catch (GenericApiError $error) {
            $this->assertSame(503, $error->status);
        }

        Http::assertSentCount(6);
    }
}
