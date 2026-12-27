<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use Padosoft\OpenApi\Data\AsObject;
use Padosoft\OpenApi\Data\Data;
use Padosoft\OpenApi\Data\Hydrator;
use Padosoft\OpenApi\Data\ListOf;
use Padosoft\OpenApi\Data\MapOf;
use Padosoft\OpenApi\Data\Serializer;
use PHPUnit\Framework\TestCase;

/** An empty PHP array must not lose whether it is a JSON array or a JSON object. */
final class DataShapeTest extends TestCase
{
    private const WIRE = '{"rows":[{},{"a":"b"}],"deep":{"a":{}},"grid":[[{}]],"either":{},"each":[{},"x"],"lists":{"a":[]},"named":[{"a":{"name":"n"}}],"none":[],"empty":{}}';

    public function test_objects_stay_objects_at_every_depth(): void
    {
        $data = new ShapedData(
            rows: [[], ['a' => 'b']],
            deep: ['a' => []],
            grid: [[[]]],
            either: [],
            each: [[], 'x'],
            lists: ['a' => []],
            named: [['a' => new NamedData('n')]],
            none: [],
            empty: [],
        );

        $this->assertSame(self::WIRE, json_encode((new Serializer)->toWire($data)));
    }

    public function test_a_shape_can_be_given_for_a_value_of_its_own(): void
    {
        $serializer = new Serializer;

        $this->assertSame('[{},{}]', json_encode($serializer->toWire([[], (object) []], new ListOf(new MapOf('string')))));
        $this->assertSame('{}', json_encode($serializer->toWire([], new MapOf('string'))));
        $this->assertSame('{}', json_encode($serializer->toWire([], new AsObject)));
        $this->assertSame('"x"', json_encode($serializer->toWire('x', new AsObject)));
        $this->assertSame('null', json_encode($serializer->toWire(null, new MapOf('string'))));
    }

    public function test_reading_gives_typed_values_at_every_depth_and_writes_them_back(): void
    {
        $wire = json_decode(self::WIRE, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $wire);

        $data = (new Hydrator)->hydrate(ShapedData::class, $wire);

        $this->assertSame([[], ['a' => 'b']], $data->rows);
        $this->assertSame(['a' => []], $data->deep);
        $this->assertInstanceOf(NamedData::class, $data->named[0]['a']);
        // What a union holds is left as it was read.
        $this->assertInstanceOf(\stdClass::class, $data->either);
        $this->assertInstanceOf(\stdClass::class, $data->each[0]);
        $this->assertSame(self::WIRE, json_encode((new Serializer)->toWire($data)));
    }
}

final readonly class NamedData implements Data
{
    public function __construct(public string $name) {}
}

final readonly class ShapedData implements Data
{
    /**
     * @param  list<array<string, string>>  $rows
     * @param  array<string, array<string, string>>  $deep
     * @param  list<list<array<string, string>>>  $grid
     * @param  list<mixed>  $each
     * @param  array<string, list<string>>  $lists
     * @param  list<array<string, NamedData>>  $named
     * @param  list<string>  $none
     * @param  array<string, string>  $empty
     */
    public function __construct(
        #[ListOf(new MapOf('string'))]
        public array $rows,
        #[MapOf(new MapOf('string'))]
        public array $deep,
        #[ListOf(new ListOf(new MapOf('string')))]
        public array $grid,
        #[AsObject]
        public mixed $either,
        #[ListOf(new AsObject)]
        public array $each,
        #[MapOf(new ListOf('string'))]
        public array $lists,
        #[ListOf(new MapOf(NamedData::class))]
        public array $named,
        #[ListOf('string')]
        public array $none,
        #[MapOf('string')]
        public array $empty,
    ) {}
}
