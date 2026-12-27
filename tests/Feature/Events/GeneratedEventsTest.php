<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use ArrayObject;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Data\Missing;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventFactory;
use Padosoft\OpenApi\Events\EventSchemas;
use Padosoft\OpenApi\Events\InvalidEvent;
use Padosoft\OpenApi\Events\Sender\Endpoints;
use Padosoft\OpenApi\Events\Sender\Outbox;
use Padosoft\OpenApi\Events\Sender\Relay;
use Padosoft\OpenApi\Events\Sender\Scope;
use Padosoft\OpenApi\Events\Signature\HttpVerifier;
use Padosoft\OpenApi\Events\Signature\KeySet;
use Padosoft\OpenApi\Events\Testing\FakeReceiver;
use Padosoft\OpenApi\Events\Testing\Webhooks;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;
use Padosoft\OpenApi\Events\WebhookRoute;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Events\BookAdded;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Events\BookAddedData;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Events\BookAddedHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Events\BookLent;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Events\BookLentData;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Events\SchemaMap;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Author;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Book;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\BookStatus;
use stdClass;

/** The generated event classes of the sample API, from the outbox to a typed handler. */
final class GeneratedEventsTest extends EventsTestCase
{
    private const URL = 'https://hooks.example.test/in';

    private FakeReceiver $receiver;

    /** @var ArrayObject<int, BookAdded> what the handler was given */
    private ArrayObject $seen;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->receiver = new FakeReceiver(new HttpVerifier(new KeySet($this->signer->verificationKey())));
        $this->app?->instance(WebhookTransport::class, $this->receiver);

        config()->set('openapi-events.schemas', SchemaMap::all());
        config()->set('openapi-events.receiver.profiles.default.url', self::URL);
        config()->set('openapi-events.receiver.profiles.default.allowed_sources', ['urn:library:catalog', 'urn:library:branch:north%20side']);
        config()->set('openapi-events.receiver.profiles.default.allowed_types', [BookAdded::TYPE, BookLent::TYPE]);
        config()->set('openapi-events.receiver.handlers', [BookAdded::TYPE => 'test.book-added']);
        WebhookRoute::post('in');

        $this->seen = new ArrayObject;
        $this->app?->instance('test.book-added', new class($this->seen) extends BookAddedHandler
        {
            /** @param ArrayObject<int, BookAdded> $seen */
            public function __construct(private readonly ArrayObject $seen) {}

            protected function on(BookAdded $event, CloudEvent $envelope): void
            {
                $this->seen->append($event);
            }
        });
    }

    private function added(): BookAdded
    {
        return new BookAdded(new BookAddedData(new Book(
            id: 'b1',
            title: 'Middlemarch',
            subtitle: null,
            isbn: '9780141439549',
            authors: [new Author('George Eliot', 1819)],
            tags: [],
            status: BookStatus::from('available'),
            publishedOn: '1871-12-01',
            // Empty records have to stay objects on the way.
            labels: [],
            revision: 1,
        )));
    }

    /** Appends to the outbox and lets the relay sign and send; returns what it sent. */
    private function send(CloudEvent $event): string
    {
        app(Endpoints::class)->register(Scope::global(), self::URL, ['*']);
        DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [$event]));
        self::assertSame(1, app(Relay::class)->run());

        return $this->receiver->requests()[0]->body;
    }

    public function test_an_event_is_sent_signed_and_read_as_its_typed_class(): void
    {
        $added = $this->added();

        $body = $this->send($added->toEvent(app(EventFactory::class), subject: 'b1'));
        $request = $this->receiver->requests()[0];
        $this->call('POST', self::URL, [], [], [], Webhooks::server($request), $body)->assertNoContent();

        self::assertStringContainsString('"labels":{}', $body);
        self::assertEquals([$added], $this->seen->getArrayCopy());
        self::assertSame(Missing::Value, $this->seen[0]?->data->labels);
    }

    public function test_the_parts_of_a_source_are_filled_and_encoded(): void
    {
        $factory = app(EventFactory::class);
        $lent = new BookLent(new BookLentData(bookId: 'b1', memberId: 'm1', dueOn: '2027-01-10'));

        $event = $lent->toEvent($factory, 'north side', causedBy: $this->added()->toEvent($factory));

        self::assertSame('urn:library:branch:north%20side', $event->source);
        self::assertSame(1, $event->hopCount);
        self::assertEquals($lent, BookLent::from($event));
        app(EventSchemas::class)->validate($event);
    }

    public function test_a_wrong_event_is_not_saved_and_takes_the_change_with_it(): void
    {
        app(Endpoints::class)->register(Scope::global(), self::URL, ['*']);
        $factory = app(EventFactory::class);
        $good = $this->added()->toEvent($factory);
        $wrong = (new BookLent(new BookLentData(bookId: 'b1', memberId: 'm1', dueOn: 'next week')))->toEvent($factory, 'north');

        try {
            DB::transaction(function () use ($good, $wrong): void {
                DB::table('openapi_inbox')->insert(['event_key' => 'the change', 'profile' => 'p', 'source' => 's', 'event_id' => 'i', 'received_at' => 0]);
                app(Outbox::class)->append(Scope::global(), [$good, $wrong]);
            });
            self::fail('the wrong event was accepted');
        } catch (InvalidEvent $invalid) {
            self::assertStringContainsString(BookLent::TYPE, $invalid->getMessage());
            self::assertSame(['data.due_on'], array_values(array_unique(array_column($invalid->issues, 'path'))));
            self::assertStringNotContainsString('next week', $invalid->getMessage());
        }

        self::assertSame(0, DB::table('openapi_inbox')->count());
        self::assertSame(0, DB::table('openapi_webhook_deliveries')->count());
    }

    public function test_missing_and_unknown_fields_are_named_and_none_is_dropped(): void
    {
        $event = app(EventFactory::class)->make(BookLent::TYPE, ['book_id' => 'b1', 'due_on' => '2027-01-10', 'added_later' => 1], source: 'urn:library:catalog');

        try {
            // Also with no subscriber: the event is wrong either way.
            DB::transaction(fn () => app(Outbox::class)->append(Scope::global(), [$event]));
            self::fail('the wrong event was accepted');
        } catch (InvalidEvent $invalid) {
            self::assertEqualsCanonicalizing([
                ['path' => 'data.member_id', 'rule' => 'required'],
                ['path' => 'data.added_later', 'rule' => 'is not in the schema'],
            ], $invalid->issues);
        }
    }

    public function test_a_type_without_a_schema_is_sent_as_it_is(): void
    {
        $event = app(EventFactory::class)->make('com.example.unregistered.v1', ['anything' => 1], source: 'urn:library:catalog');

        self::assertStringContainsString('"anything":1', $this->send($event));
    }

    public function test_every_generated_schema_registers_and_refuses_wrong_data(): void
    {
        $files = glob(dirname((new \ReflectionClass(SchemaMap::class))->getFileName() ?: '', 2).'/json-schemas/events/*.json') ?: [];
        self::assertCount(count($files), SchemaMap::all());

        $wrong = new stdClass;
        $wrong->book_id = 7;
        foreach (array_keys(SchemaMap::all()) as $type) {
            $event = app(EventFactory::class)->make($type, $wrong, source: 'urn:library:catalog');
            $request = Webhooks::request($this->signer, self::URL, $event);
            $this->call('POST', self::URL, [], [], [], Webhooks::server($request), $request->body)->assertStatus(422);
        }
        self::assertCount(0, $this->seen);
    }
}
