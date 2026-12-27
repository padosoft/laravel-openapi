<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Events;

use InvalidArgumentException;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventContext;
use Padosoft\OpenApi\Events\EventFactory;
use Padosoft\OpenApi\Events\EventReader;
use Padosoft\OpenApi\Events\EventSchemas;
use Padosoft\OpenApi\Events\InvalidEvent;
use Padosoft\OpenApi\Events\UnknownFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class EnvelopeTest extends TestCase
{
    private const EVENT = '{"specversion":"1.0","id":"1","source":"urn:x","type":"com.x.y.v1","subject":"s","time":"2026-12-27T10:00:00Z","datacontenttype":"application/json","dataschema":"https://docs.example/s.json","correlationid":"c","causationid":"d","hopcount":2,"data":{"empty":{},"list":[],"n":1.0},"myext":"v"}';

    public function test_round_trip_keeps_empty_objects(): void
    {
        $event = EventReader::single(self::EVENT);

        self::assertSame(2, $event->hopCount);
        self::assertSame(['myext' => 'v'], $event->extensions);
        self::assertEquals(json_decode(self::EVENT), json_decode($event->toJson()));
        self::assertStringContainsString('"empty":{},"list":[],"n":1.0', $event->toJson());
    }

    public function test_batch(): void
    {
        $events = EventReader::batch('['.self::EVENT.','.self::EVENT.']');

        self::assertCount(2, $events);
        self::assertCount(2, EventReader::batch(CloudEvent::toBatchJson($events)));
        self::assertSame([], EventReader::batch('[]'));

        $this->expectException(InvalidEvent::class);
        EventReader::batch('['.self::EVENT.','.self::EVENT.']', 1);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function broken(): iterable
    {
        $changes = [
            'no id' => ['id' => null], 'empty id' => ['id' => ''], 'numeric id' => ['id' => 5],
            'no source' => ['source' => null], 'source with space' => ['source' => 'a b'], 'no type' => ['type' => null],
            'old specversion' => ['specversion' => '0.3'], 'bad time' => ['time' => '2026-02-30T10:00:00Z'],
            'time without zone' => ['time' => '2026-12-27T10:00:00'], 'string hopcount' => ['hopcount' => '1'],
            'negative hopcount' => ['hopcount' => -1], 'list data' => ['data' => [1]], 'string data' => ['data' => 'x'],
            'binary data' => ['data_base64' => 'eA=='], 'xml' => ['datacontenttype' => 'application/xml'],
            'relative schema' => ['dataschema' => '/a'], 'control character' => ['subject' => "a\nb"],
            'bad extension name' => ['trace_id' => 'x'], 'object extension' => ['ext' => ['a' => 1]],
        ];

        foreach ($changes as $name => $change) {
            yield $name => [$change];
        }
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('broken')]
    public function test_strict_reading(array $change): void
    {
        $event = json_decode(self::EVENT, true, 16, JSON_THROW_ON_ERROR);

        $this->expectException(InvalidEvent::class);
        EventReader::single(json_encode(array_replace($event, $change), JSON_THROW_ON_ERROR));
    }

    public function test_a_caused_event_copies_the_correlation_and_counts_hops(): void
    {
        $context = new EventContext;
        $factory = new EventFactory($context, 'urn:x');
        $first = $factory->make('com.x.a.v1', []);
        $second = $context->handling($first, fn (): CloudEvent => $factory->make('com.x.b.v1', ['k' => 1]));

        self::assertSame([$first->id, null, 0], [$first->correlationId, $first->causationId, $first->hopCount]);
        self::assertSame([$first->id, $first->id, 1], [$second->correlationId, $second->causationId, $second->hopCount]);
        self::assertNull($context->current());
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first->id);
        self::assertStringContainsString('"data":{}', $first->toJson());
    }

    public function test_unknown_fields_are_dropped_at_every_depth(): void
    {
        $schema = json_decode('{"type":"object","additionalProperties":false,"$defs":{"item":{"type":"object","properties":{"a":{}}}},
            "properties":{"items":{"type":"array","items":{"$ref":"#/$defs/item"}},"labels":{"type":"object","additionalProperties":{"type":"string"}},
            "free":{"type":"object"},"either":{"anyOf":[{"properties":{"x":{}}},{"properties":{"y":{}}}]}}}');
        $data = json_decode('{"items":[{"a":1,"new":2}],"labels":{"any":"z"},"free":{"k":1},"either":{"x":1,"y":2,"z":3},"extra":true}');
        self::assertInstanceOf(stdClass::class, $schema);
        self::assertInstanceOf(stdClass::class, $data);

        [$clean, $dropped] = UnknownFields::drop($data, $schema);

        self::assertSame('{"items":[{"a":1}],"labels":{"any":"z"},"free":{"k":1},"either":{"x":1,"y":2}}', json_encode($clean));
        self::assertSame(['data.items.0.new', 'data.either.z', 'data.extra'], $dropped);
    }

    public function test_an_integer_extension_fits_32_bits(): void
    {
        $json = static fn (string $n): string => '{"specversion":"1.0","id":"1","source":"urn:a","type":"t","seq":'.$n.'}';

        foreach (['-2147483648', '2147483647'] as $fits) {
            self::assertSame((int) $fits, EventReader::single($json($fits))->extensions['seq']);
        }

        foreach ([-2147483649, 2147483648] as $tooBig) {
            foreach ([
                static fn (): CloudEvent => EventReader::single($json((string) $tooBig)),
                static fn (): CloudEvent => new CloudEvent('1', 'urn:a', 't', extensions: ['seq' => $tooBig]),
            ] as $make) {
                try {
                    $make();
                    self::fail((string) $tooBig);
                } catch (InvalidEvent) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_unknown_fields_under_a_recursive_union_are_found_in_little_memory(): void
    {
        $node = ['type' => 'object', 'properties' => ['c' => ['$ref' => '#/$defs/N']]];
        $schema = json_decode(json_encode(['$defs' => ['N' => ['anyOf' => [$node, $node]]], '$ref' => '#/$defs/N'], JSON_THROW_ON_ERROR));
        $data = json_decode(str_repeat('{"c":', 40).'{"extra":1}'.str_repeat('}', 40));
        self::assertInstanceOf(stdClass::class, $schema);
        self::assertInstanceOf(stdClass::class, $data);

        [, $dropped] = UnknownFields::drop($data, $schema);

        self::assertSame(['data.'.str_repeat('c.', 40).'extra'], $dropped);
    }

    public function test_data_too_costly_to_check_is_not_validated(): void
    {
        $node = ['type' => 'object', 'properties' => ['c' => ['$ref' => '#/$defs/N']]];
        $schemas = new EventSchemas;
        $schemas->register('x', ['$defs' => ['N' => ['anyOf' => [$node, $node]]], '$ref' => '#/$defs/N']);
        $data = json_decode(str_repeat('{"c":', 40).'1'.str_repeat('}', 40));
        self::assertInstanceOf(stdClass::class, $data);

        self::assertSame(
            [['path' => 'data', 'rule' => 'too_complex']],
            $schemas->validate(new CloudEvent('1', 'urn:a', 'x', $data)),
        );
    }

    public function test_checking_data_does_not_write_defaults_into_it(): void
    {
        $schemas = new EventSchemas;
        $schemas->register('x', ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'default' => 'added']]]);
        $event = new CloudEvent('1', 'urn:a', 'x', new stdClass);

        self::assertSame([], $schemas->validate($event));
        self::assertSame([], (array) $event->data);
    }

    public function test_a_reference_the_limits_cannot_follow_is_refused_at_registration(): void
    {
        $schemas = new EventSchemas;
        $schemas->register('fine', ['$defs' => ['a' => ['type' => 'string']], 'properties' => ['a' => ['$ref' => '#/$defs/a'], 'b' => ['$ref' => '#']]]);

        foreach ([['$ref' => 'other.json'], ['$ref' => '#anchor'], ['$dynamicRef' => '#node']] as $reference) {
            try {
                $schemas->register('x', ['properties' => ['a' => $reference]]);
                self::fail('accepted '.json_encode($reference));
            } catch (InvalidArgumentException) {
                self::assertNull($schemas->get('x'));
            }
        }
    }
}
