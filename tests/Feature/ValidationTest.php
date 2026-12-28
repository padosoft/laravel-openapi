<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksEndpoint;
use Padosoft\OpenApi\Tests\TestCase;

final class ValidationTest extends TestCase
{
    public function test_every_invalid_field_is_reported_with_a_pointer(): void
    {
        $response = $this->api()->call(CreateBookEndpoint::class, body: [
            'title' => '',
            'authors' => [['name' => 7, 'extra' => true]],
            'tags' => ['ok', str_repeat('x', 31)],
            'published_on' => 'yesterday',
            'labels' => ['shelf' => 3],
            'colour' => 'red',
        ]);

        $response->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json');
        $this->assertSame([
            '/body/authors/0/born' => 'required',
            '/body/authors/0/extra' => 'unknown_field',
            '/body/authors/0/name' => 'invalid_type',
            '/body/colour' => 'unknown_field',
            '/body/isbn' => 'required',
            '/body/labels/shelf' => 'invalid_type',
            '/body/published_on' => 'invalid_format',
            '/body/tags/1' => 'too_long',
            '/body/title' => 'too_short',
        ], $this->issues($response));
        $this->assertSame(0, $this->probe()->runs['books.create'] ?? 0);
    }

    public function test_an_empty_object_is_not_an_empty_list(): void
    {
        $key = '"k"';
        $send = fn (string $json) => $this->call('POST', '/v1/books', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key], $json);
        $this->api();

        $this->assertSame(['/body' => 'invalid_type'], $this->issues($send('[]')));
        $this->assertSame(
            ['/body/authors' => 'invalid_type', '/body/labels' => 'invalid_type'],
            $this->issues($send('{"title":"t","isbn":"9780306406157","authors":{},"labels":[]}')),
        );
        $send('{"title":"t","isbn":"9780306406157","authors":[{"name":"a","born":null}],"labels":{}}')->assertCreated();
        $this->assertStringContainsString('"labels":{}', (string) $send('{"title":"t","isbn":"9780306406157","authors":[{"name":"a","born":null}],"labels":{}}')->getContent());
    }

    public function test_query_values_are_converted_by_the_schema(): void
    {
        $this->book();

        $this->api()->call(ListBooksEndpoint::class, query: ['limit' => 1, 'has_subtitle' => false, 'status' => ['available']])->assertOk();
        $this->api()->call(ListBooksEndpoint::class, query: ['status' => ['available', 'lent']])->assertOk();
        // A title made of digits stays text.
        $this->api()->call(ListBooksEndpoint::class, query: ['title' => '1984'])->assertOk();

        foreach (['limit=1.5' => 'invalid_type', 'limit=01' => 'invalid_type', 'limit=' => 'invalid_type', 'limit=+1' => 'invalid_type', 'limit=101' => 'too_big'] as $query => $code) {
            $this->assertSame(['/query/limit' => $code], $this->issues($this->raw('GET', "/v1/books?$query", contentType: null)), $query);
        }

        $this->assertSame(['/query/has_subtitle' => 'invalid_type'], $this->issues($this->raw('GET', '/v1/books?has_subtitle=1')));
        $this->assertSame(['/query/limit' => 'invalid_type'], $this->issues($this->raw('GET', '/v1/books?limit=1&limit=2')));
        $this->assertSame(['/query/colour' => 'unknown_field'], $this->issues($this->raw('GET', '/v1/books?colour=red')));
        $this->assertSame(['/query/status/1' => 'invalid_value'], $this->issues($this->raw('GET', '/v1/books?status=lent&status=gone')));
        $this->raw('GET', '/v1/books?title=%FF')->assertStatus(422);
        $this->raw('GET', '/v1/books?%00=1')->assertStatus(422);
    }

    public function test_path_and_header_values_are_checked(): void
    {
        $this->book();
        $this->api();

        $this->assertSame(['/params/book_id' => 'invalid_format'], $this->issues($this->raw('GET', '/v1/books/nope')));

        $response = $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: ['member_id' => 'm', 'days' => 1], headers: ['X-Library-Branch' => 'two']);
        $this->assertSame(['/headers/X-Library-Branch' => 'invalid_type'], $this->issues($response));

        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_1'], body: ['member_id' => 'm', 'days' => 1], headers: ['x-library-branch' => '2'])->assertCreated();
    }

    public function test_server_rules_of_the_handler_are_checked(): void
    {
        $response = $this->api()->call(CreateBookEndpoint::class, body: ['isbn' => '9780306406158'] + self::newBook());

        $this->assertSame(['/body/isbn' => 'invalid_checksum'], $this->issues($response));
        $this->assertSame(0, $this->probe()->runs['books.create'] ?? 0);
    }

    public function test_a_patch_keeps_null_apart_from_absent(): void
    {
        $this->book(subtitle: 'A novel');

        $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['title' => 'Other'], ifMatch: '"r1"')
            ->assertOk()->assertJsonPath('subtitle', 'A novel')->assertJsonPath('published_on', '1980-09-01');

        $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['subtitle' => null, 'tags' => []], ifMatch: '"r2"')
            ->assertOk()->assertJsonPath('subtitle', null)->assertJsonPath('title', 'Other')->assertJsonPath('tags', []);

        $this->api()->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertJsonPath('subtitle', null)->assertHeader('ETag', '"r3"');
    }

    public function test_plain_json_sent_to_a_patch_is_a_merge_patch_too(): void
    {
        $this->book(subtitle: 'An old one', revision: 1);

        $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_1'], body: ['subtitle' => null], headers: ['Content-Type' => 'application/json'], ifMatch: '"r1"')
            ->assertOk()->assertJsonPath('subtitle', null)->assertJsonPath('title', 'Il nome della rosa');
    }

    public function test_bodies_that_cannot_be_read(): void
    {
        $this->api();

        $this->raw('POST', '/v1/books', '{"title":')->assertStatus(400)->assertJsonPath('code', 'invalid_json');
        $this->raw('POST', '/v1/books', 'title=x', 'application/x-www-form-urlencoded')
            ->assertStatus(415)->assertHeader('Accept', 'application/json')->assertJsonPath('code', 'unsupported_media_type');
        $this->raw('POST', '/v1/books', '{}', 'application/json; charset=latin1')->assertStatus(415);
        $this->raw('PATCH', '/v1/books/bok_1', '{}', 'text/plain')
            ->assertStatus(415)->assertHeader('Accept-Patch', 'application/merge-patch+json, application/json');
        $this->assertSame(['/body' => 'required'], $this->issues($this->raw('POST', '/v1/books', '')));
        $this->assertSame(['/body' => 'unknown_field'], $this->issues($this->raw('GET', '/v1/books', '{"a":1}')));
        $this->getJson('/v1/books')->assertOk();

        config(['openapi.max_body_bytes' => 10]);
        $this->raw('POST', '/v1/books', '{"title":"long enough"}')->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
    }
}
