<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Validation\ComplexityGuard;
use Padosoft\OpenApi\Validation\SchemaPruner;
use Padosoft\OpenApi\Validation\SchemaStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Schemas written for one case each: the guard, the pruner and references between files. */
final class SchemaFaultsTest extends TestCase
{
    private const BASE = 'https://openapi.invalid/faults/';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/openapi-faults-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->folder.'/*') ?: []);
        rmdir($this->folder);
    }

    public function test_many_values_beside_each_other_are_not_multiplied(): void
    {
        $api = $this->files(['Tree.json' => $this->tree()]);
        $store = new SchemaStore;

        foreach ([1100, 5000] as $count) {
            $value = $this->decoded(['kids' => array_fill(0, $count, ['meta' => ['v' => ['a' => 1]]])]);

            $this->assertFalse((new ComplexityGuard($store))->tooComplex($api, 'Tree.json', $value, 1024), "$count items");
            $this->assertNull($store->validate($api, 'Tree.json', $value));
        }
    }

    public function test_the_work_of_a_whole_value_has_a_limit_too(): void
    {
        $api = $this->files(['Tree.json' => $this->tree()]);
        $value = $this->decoded(['kids' => array_fill(0, 100, ['meta' => ['v' => ['a' => 1]]])]);

        $this->assertTrue((new ComplexityGuard(new SchemaStore))->tooComplex($api, 'Tree.json', $value, 1024, total: 100));
    }

    public function test_what_hangs_below_a_multiplied_value_is_counted(): void
    {
        $api = $this->files(['Deep.json' => [
            'type' => 'object',
            'properties' => ['list' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            'anyOf' => [['properties' => ['a' => ['$ref' => 'Deep.json']]], ['properties' => ['a' => ['$ref' => 'Deep.json']]]],
        ]]);
        $value = json_decode(str_repeat('{"a":', 8).'{"list":['.implode(',', array_fill(0, 200, 1)).']}'.str_repeat('}', 8));

        // 256 ways down to 200 numbers.
        $this->assertTrue((new ComplexityGuard(new SchemaStore))->tooComplex($api, 'Deep.json', $value, 1024, total: 40_000));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function branching(): array
    {
        $child = ['properties' => ['a' => ['$ref' => 'D.json']]];

        return [
            'dependentSchemas' => [['dependentSchemas' => ['a' => $child]]],
            'dependencies' => [['dependencies' => ['a' => $child]]],
            'if and then' => [['if' => $child, 'then' => true]],
            'then' => [['if' => true, 'then' => $child]],
            'else' => [['if' => false, 'else' => $child]],
            'not' => [['not' => ['not' => $child]]],
        ];
    }

    /** @param array<string, mixed> $keywords */
    #[DataProvider('branching')]
    public function test_every_keyword_that_goes_down_again_is_counted(array $keywords): void
    {
        $api = $this->files(['D.json' => ['type' => 'object', 'properties' => ['a' => ['$ref' => 'D.json']]] + $keywords]);
        $guard = new ComplexityGuard(new SchemaStore);

        $this->assertFalse($guard->tooComplex($api, 'D.json', json_decode(str_repeat('{"a":', 5).'{}'.str_repeat('}', 5)), 1024));
        $this->assertTrue($guard->tooComplex($api, 'D.json', json_decode(str_repeat('{"a":', 30).'{}'.str_repeat('}', 30)), 1024));
    }

    public function test_a_schema_held_in_memory_is_measured_the_same_way(): void
    {
        $guard = new ComplexityGuard(new SchemaStore);
        $tag = fn (string $kind): array => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['const' => $kind], 'a' => ['$ref' => '#']]];
        $recursive = $this->node(['$defs' => ['n' => ['anyOf' => [$tag('a'), $tag('b')]]], '$ref' => '#/$defs/n']);
        $value = json_decode(str_repeat('{"t":"a","a":', 30).'{"t":"a"}'.str_repeat('}', 30));

        // Every branch is tried here: these schemas are not rewritten.
        $this->assertTrue($guard->tooComplexFor($recursive, $value, 1024));
        $this->assertFalse($guard->tooComplexFor($recursive, json_decode('{"t":"a","a":{"t":"b"}}'), 1024));
        $this->assertFalse($guard->tooComplexFor($this->node(['properties' => ['a' => ['anyOf' => [['type' => 'object'], ['type' => 'object']]]]]), $value, 1));
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function answers(): array
    {
        $text = ['type' => 'string'];
        $kind = ['type' => 'object', 'properties' => ['kind' => $text], 'required' => ['kind']];
        $card = ['properties' => ['kind' => ['const' => 'card']]];
        $last4 = ['properties' => ['last4' => $text], 'required' => ['last4']];
        $iban = ['properties' => ['iban' => $text]];
        $closed = fn (array $properties, array $required): array => ['type' => 'object', 'properties' => $properties, 'required' => $required];
        $plain = $closed(['id' => $text, 'name' => $text, 'owner' => $closed(['id' => $text], [])], ['id', 'name']);
        $admin = $closed(['id' => $text, 'name' => $text, 'passwordHash' => $text, 'owner' => $closed(['id' => $text, 'token' => $text], []), 'role' => ['const' => 'admin']], ['id', 'name', 'role']);

        return [
            'declared in then' => [$kind + ['if' => $card, 'then' => $last4, 'else' => $iban], '{"kind":"card","last4":"4242","iban":"x"}', '{"kind":"card","last4":"4242"}'],
            'declared in else' => [$kind + ['if' => $card, 'then' => $last4, 'else' => $iban], '{"kind":"bank","last4":"4242","iban":"x"}', '{"kind":"bank","iban":"x"}'],
            'declared in the if' => [['type' => 'object', 'if' => ['properties' => ['kind' => $text]], 'then' => $iban], '{"kind":"a","iban":"x","secret":1}', '{"kind":"a","iban":"x"}'],
            'an if that only the validator can judge' => [$kind + ['if' => ['properties' => ['kind' => ['pattern' => '^c']]], 'then' => $last4, 'else' => $iban], '{"kind":"card","last4":"4242","x":1}', '{"kind":"card","last4":"4242"}'],
            'declared in dependentSchemas' => [$kind + ['dependentSchemas' => ['kind' => $last4]], '{"kind":"a","last4":"1","x":1}', '{"kind":"a","last4":"1"}'],
            'no branch holds it' => [['anyOf' => [$plain, $admin]], '{"id":"1","name":null,"passwordHash":"SECRET","owner":{"id":"2","token":"SECRET"}}', '{"id":"1","name":null,"owner":{"id":"2"}}'],
            'no branch holds it, oneOf' => [['oneOf' => [$admin, $plain, ['type' => 'null']]], '{"id":1,"passwordHash":"SECRET"}', '{"id":1}'],
            'the only branch of its kind' => [['anyOf' => [$plain, ['type' => 'null']]], '{"id":1,"name":"a","x":1}', '{"id":1,"name":"a"}'],
        ];
    }

    /** @param array<string, mixed> $schema */
    #[DataProvider('answers')]
    public function test_an_answer_keeps_what_applies_to_it(array $schema, string $sent, string $kept): void
    {
        $api = $this->files(['A.json' => $schema]);

        $this->assertSame($kept, json_encode((new SchemaPruner(new SchemaStore))->prune($api, 'A.json', json_decode($sent))));
    }

    public function test_a_wrong_answer_of_many_independent_unions_keeps_only_what_is_declared_outside(): void
    {
        $text = ['type' => 'string'];
        // Every union declares `c` in both branches, and neither branch holds the answer.
        $union = fn (int $n): array => ['anyOf' => [
            ['type' => 'object', 'properties' => ["c$n" => $text, "a$n" => $text], 'required' => ["a$n"]],
            ['type' => 'object', 'properties' => ["c$n" => $text, "b$n" => $text], 'required' => ["b$n"]],
        ]];
        $schema = fn (int $unions): array => [
            'type' => 'object',
            'properties' => ['id' => $text, 'owner' => ['type' => 'object'], 'list' => ['type' => 'array']],
            'allOf' => array_map($union, range(0, $unions - 1)),
        ];
        $api = $this->files(['Few.json' => $schema(3), 'Many.json' => $schema(20), 'Bare.json' => ['allOf' => array_map($union, range(0, 19))]]);
        $pruner = new SchemaPruner(new SchemaStore);
        $sent = '{"id":"1","c0":"x","c19":"x","secret":"x","owner":{"token":"x"},"list":[{"token":"x"},2]}';

        $this->assertSame('{"id":"1","c0":"x","owner":{"token":"x"},"list":[{"token":"x"},2]}', json_encode($pruner->prune($api, 'Few.json', json_decode('{"id":"1","c0":"x","secret":"x","owner":{"token":"x"},"list":[{"token":"x"},2]}'))));

        $started = microtime(true);
        $this->assertSame('{"id":"1","owner":{},"list":[{},2]}', json_encode($pruner->prune($api, 'Many.json', json_decode($sent))));
        $this->assertSame('{}', json_encode($pruner->prune($api, 'Bare.json', json_decode($sent))));
        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    public function test_a_wrong_answer_of_a_recursive_union_is_pruned_at_once(): void
    {
        $node = ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'child' => ['$ref' => 'N.json']], 'required' => ['name']];
        $api = $this->files(['N.json' => ['anyOf' => [$node, $node]]]);
        $value = json_decode(str_repeat('{"child":', 40).'{"x":1}'.str_repeat('}', 40));
        $started = microtime(true);

        (new SchemaPruner(new SchemaStore))->prune($api, 'N.json', $value);

        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    /** @return array<string, array{string, string}> A pointer into P.json, and a value that fits it. */
    public static function pointers(): array
    {
        return [
            'another file' => ['P.json#/anyOf/0', '{"t":"a"}'],
            'the whole address' => [self::BASE.'P.json#/anyOf/0', '{"t":"a"}'],
            'the null branch' => ['P.json#/anyOf/2', 'null'],
            'inside a branch' => ['P.json#/anyOf/1/properties/t', '"b"'],
            'a union inside a union' => ['P.json#/anyOf/1/properties/deeper/oneOf/1', '{"t":"d"}'],
        ];
    }

    #[DataProvider('pointers')]
    public function test_a_reference_may_point_into_a_branch(string $pointer, string $good): void
    {
        $tagged = fn (string $tag, array $more = []): array => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['const' => $tag]] + $more];
        $api = $this->files([
            'P.json' => ['anyOf' => [$tagged('a'), $tagged('b', ['deeper' => ['oneOf' => [$tagged('c'), $tagged('d')]]]), ['type' => 'null']]],
            'Q.json' => ['type' => 'object', 'properties' => ['x' => ['$ref' => $pointer], 'y' => ['$ref' => 'P.json']]],
        ]);
        $store = new SchemaStore;

        $this->assertNull($store->validate($api, 'Q.json', json_decode('{"y":{"t":"b"},"x":'.$good.'}')));
        $this->assertNotNull($store->validate($api, 'Q.json', json_decode('{"x":{"t":"z"}}')));
        $this->assertNotNull($store->validate($api, 'Q.json', json_decode('{"y":{"t":"z"}}')));
        $this->assertSame('{"y":{"t":"b"}}', json_encode((new SchemaPruner($store))->prune($api, 'Q.json', json_decode('{"y":{"t":"b","z":1}}'))));
        $this->assertFalse((new ComplexityGuard($store))->tooComplex($api, 'Q.json', json_decode('{"x":'.$good.'}'), 1024));
    }

    /** @return array<string, mixed> A recursive schema with an untagged union that is not recursive itself. */
    private function tree(): array
    {
        $leaf = fn (string $name): array => ['type' => 'object', 'properties' => ['v' => ['type' => 'object', 'properties' => [$name => ['type' => 'integer']]]]];

        return ['type' => 'object', 'properties' => [
            'kids' => ['type' => 'array', 'items' => ['$ref' => 'Tree.json']],
            'meta' => ['anyOf' => [$leaf('a'), $leaf('b')]],
        ]];
    }

    /** @param array<string, array<string, mixed>> $files */
    private function files(array $files): Api
    {
        foreach ($files as $name => $schema) {
            file_put_contents($this->folder.'/'.$name, (string) json_encode(['$id' => self::BASE.$name] + $schema));
        }

        return new Api('Faults', '1', 1, 'https://example.org/', self::BASE, $this->folder, []);
    }

    /** @param array<string, mixed> $schema */
    private function node(array $schema): stdClass
    {
        $node = $this->decoded($schema);
        $this->assertInstanceOf(stdClass::class, $node);

        return $node;
    }

    /** @param array<string, mixed> $value */
    private function decoded(array $value): mixed
    {
        return json_decode((string) json_encode($value));
    }
}
