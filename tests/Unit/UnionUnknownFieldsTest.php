<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Validation\SchemaPruner;
use Padosoft\OpenApi\Validation\SchemaStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A branch of a union that cannot hold an object says nothing about the object's fields. It must not
 * make a field that no schema names pass in a request, or stay in an answer.
 */
final class UnionUnknownFieldsTest extends TestCase
{
    private const NAMED = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'additionalProperties' => false];

    /** @return array<string, array{array<string, mixed>}> */
    public static function others(): array
    {
        $branches = [
            'string' => ['type' => 'string'],
            'array' => ['type' => 'array', 'items' => ['type' => 'string']],
            'list of objects' => ['type' => 'array', 'items' => self::NAMED],
            'boolean' => ['type' => 'boolean'],
            'integer' => ['type' => 'integer'],
            'null' => ['type' => 'null'],
            'constant' => ['const' => 'none'],
            'choice' => ['enum' => ['a', 'b']],
            'reference' => ['$ref' => '#/$defs/text'],
            'all of' => ['allOf' => [['$ref' => '#/$defs/text'], ['minLength' => 1]]],
            'nested union' => ['anyOf' => [['type' => 'string'], ['oneOf' => [['type' => 'boolean'], ['const' => 3]]]]],
        ];

        return array_map(fn (array $branch): array => [$branch], $branches);
    }

    /** @param array<string, mixed> $other */
    #[DataProvider('others')]
    public function test_an_unknown_field_is_refused_in_a_request_and_removed_from_an_answer(array $other): void
    {
        foreach (['anyOf', 'oneOf'] as $keyword) {
            foreach ([[self::NAMED, $other], [$other, self::NAMED]] as $branches) {
                $text = ['text' => ['type' => 'string']];
                $this->judgeValue(['type' => 'object', 'properties' => ['value' => [$keyword => $branches]], 'additionalProperties' => false, '$defs' => $text]);
                $this->judgeValue(['type' => 'object', 'properties' => ['value' => ['$ref' => '#/$defs/union']], 'additionalProperties' => false, '$defs' => $text + ['union' => [$keyword => $branches]]]);
            }
        }
    }

    /**
     * Two branches that are objects, one of which cannot hold what was sent: its fields do not count.
     *
     * @return array<string, array{array<string, mixed>, array<string, mixed>, string, string}>
     */
    public static function objects(): array
    {
        $closed = fn (array $properties, array $required = []): array => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
        $text = ['type' => 'string'];
        $inner = $closed(['b' => $text]);

        return [
            'text against an object, one level down' => [$closed(['a' => $text, 'isAdmin' => ['type' => 'boolean']]), $closed(['a' => $inner]), '{"a":{"b":"x"}}', '"isAdmin":true'],
            'numbers against objects in a list' => [
                $closed(['a' => ['type' => 'array', 'items' => ['type' => 'integer']], 'isAdmin' => ['type' => 'boolean']]),
                $closed(['a' => ['type' => 'array', 'items' => $inner]]), '{"a":[{"b":"x"}]}', '"isAdmin":true',
            ],
            'another constant' => [$closed(['a' => ['const' => 'no'], 'isAdmin' => ['type' => 'boolean']]), $closed(['a' => $text]), '{"a":"yes"}', '"isAdmin":true'],
            'another choice through a reference' => [$closed(['a' => ['$ref' => '#/$defs/no'], 'isAdmin' => ['type' => 'boolean']]), $closed(['a' => $text]), '{"a":"yes"}', '"isAdmin":true'],
            'a field it requires is not there' => [$closed(['a' => $text, 'other' => $text, 'isAdmin' => ['type' => 'boolean']], ['other']), $closed(['a' => $text]), '{"a":"x"}', '"isAdmin":true'],
            'all of' => [['allOf' => [['type' => 'object', 'properties' => ['a' => $inner, 'isAdmin' => ['type' => 'boolean']]], ['required' => ['other']]]], $closed(['a' => $text]), '{"a":"x"}', '"isAdmin":true'],
            'a nested union' => [['anyOf' => [$closed(['a' => ['type' => 'integer'], 'isAdmin' => ['type' => 'boolean']]), $closed(['a' => ['type' => 'boolean'], 'isAdmin' => ['type' => 'boolean']])]], $closed(['a' => $text]), '{"a":"x"}', '"isAdmin":true'],
        ];
    }

    /**
     * @param  array<string, mixed>  $cannot
     * @param  array<string, mixed>  $can
     */
    #[DataProvider('objects')]
    public function test_a_branch_that_cannot_hold_the_value_does_not_make_its_fields_known(array $cannot, array $can, string $value, string $extra): void
    {
        foreach ([[$cannot, $can], [$can, $cannot]] as $branches) {
            $this->judge(['anyOf' => $branches, '$defs' => ['no' => ['enum' => ['no', 'never']]]], $value, substr($value, 0, -1).','.$extra.'}');
        }
    }

    /** @param array<string, mixed> $schema */
    private function judgeValue(array $schema): void
    {
        $this->judge($schema, '{"value":{"name":"x"}}', '{"value":{"name":"x","isAdmin":true}}');
    }

    /** @param array<string, mixed> $schema */
    private function judge(array $schema, string $allowed, string $sent): void
    {
        $folder = sys_get_temp_dir().'/openapi-fields-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $base = 'https://openapi.invalid/fields/';
        file_put_contents("$folder/s.json", (string) json_encode(['$id' => $base.'s.json'] + $schema));
        $api = new Api('Fields', '1', 1, 'https://example.org/', $base, $folder, []);
        $store = new SchemaStore;
        $value = json_decode($sent);

        try {
            $case = (string) json_encode($schema);
            $this->assertNull($store->validate($api, 's.json', json_decode($allowed)), $case);
            $this->assertNotNull($store->validate($api, 's.json', $value), $case);
            $this->assertSame($allowed, json_encode((new SchemaPruner($store))->prune($api, 's.json', $value)), $case);
        } finally {
            unlink("$folder/s.json");
            rmdir($folder);
        }
    }
}
