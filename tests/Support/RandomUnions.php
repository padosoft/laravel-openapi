<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Support;

use Random\Engine\Mt19937;
use Random\Randomizer;
use stdClass;

/**
 * Random schemas with unions, tagged and almost tagged, and values that nearly fit them. The names,
 * tags and types are few on purpose, so that values often match.
 */
final class RandomUnions
{
    private const TAGS = ['a', 'b', 'c', 1, true];

    private const FIELDS = ['x', 'y', 'child', 'list'];

    private Randomizer $random;

    /** @var list<list<string|int|bool>> The tags of the branches of the last schema, for the values. */
    private array $used = [];

    /** Whether the current schema may use `unevaluatedProperties`. Half of them must not. */
    private bool $annotations = true;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /** @return array<string, mixed> */
    public function schema(string $file, string $base): array
    {
        $defs = [];
        $this->used = [];
        $this->annotations = $this->chance(2);
        $defs['u'] = $this->union($defs, '#/$defs/u', 'u');
        $defs['inner'] = $this->union($defs, '#/$defs/u', 'inner');
        $root = ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => $base.$file, '$defs' => $defs];

        return $root + match ($this->annotations ? $this->pick(5) : [0, 1, 4][$this->pick(3)]) {
            0 => ['$ref' => '#/$defs/u'],
            1 => ['anyOf' => [['$ref' => '#/$defs/u'], ['type' => 'null']]],
            2 => ['$ref' => '#/$defs/u', 'unevaluatedProperties' => false],
            3 => ['allOf' => [['$ref' => '#/$defs/u']], 'properties' => ['y' => ['type' => ['integer', 'string']]], 'unevaluatedProperties' => false],
            default => ['type' => 'array', 'items' => ['$ref' => '#/$defs/u']],
        };
    }

    public function value(): mixed
    {
        return $this->chance(8) ? [$this->object(3), $this->object(3)] : $this->object(3);
    }

    /**
     * @param  array<string, mixed>  $defs
     * @return array<string, mixed>
     */
    private function union(array &$defs, string $self, string $name): array
    {
        $tag = ['kind', 'type'][$this->pick(2)];
        $second = $this->chance(4) ? ($tag === 'kind' ? 'type' : 'kind') : null;
        $tags = $this->random->shuffleArray(self::TAGS);
        // With unevaluatedProperties around, open branches show which annotations arrive.
        $closed = $this->chance(2);
        $branches = [];

        for ($index = 0, $count = 2 + $this->pick(3); $index < $count; $index++) {
            $value = $this->chance(12) ? $tags[0] : $tags[$index];
            $this->used[] = [$tag, $value];
            $properties = [$tag => $this->constant($defs, $value)];
            $required = [$tag];

            if ($second !== null) {
                $other = $tags[($index + 1) % 5];
                $this->used[] = [$second, $other];
                $properties[$second] = ['const' => $other];
                $required[] = $second;
            }

            foreach (self::FIELDS as $field) {
                if ($this->chance(3)) {
                    $properties[$field] = match ($field) {
                        'x' => ['type' => 'string'],
                        'y' => ['type' => 'integer'],
                        'child' => ['anyOf' => [['$ref' => $self], ['type' => 'null']]],
                        default => ['type' => 'array', 'items' => ['$ref' => $self]],
                    };

                    if ($this->chance(4)) {
                        $required[] = $field;
                    }
                }
            }

            // Sometimes the branch is not quite tagged.
            if ($this->chance(20)) {
                $required = array_values(array_diff($required, [$tag]));
            }

            $branch = ['properties' => $properties, 'required' => $required];

            if (! $this->chance(20)) {
                $branch = ['type' => 'object'] + $branch;
            }

            $key = "$name$index";
            $branch = match ($this->pick(5)) {
                // Through a reference.
                0 => $this->define($defs, $key, $branch + ($closed ? ['additionalProperties' => false] : [])),
                // Split over allOf, the tag on one side.
                1 => ['allOf' => [$this->define($defs, $key, $branch), ['properties' => ['x' => ['type' => ['string', 'integer']]]]]]
                    + ($closed && $this->annotations ? ['unevaluatedProperties' => false] : []),
                2 => $branch + ($closed ? [$this->annotations ? 'unevaluatedProperties' : 'additionalProperties' => false] : []),
                default => $branch + ($closed ? ['additionalProperties' => false] : []),
            };
            $branches[] = $branch;
        }

        if ($name === 'u' && $this->chance(5)) {
            // A union inside a union.
            $branches[] = ['$ref' => '#/$defs/inner'];
        }

        if ($this->chance(3)) {
            $branches[] = ['type' => 'null'];
        }

        $union = [$this->chance(2) ? 'anyOf' : 'oneOf' => $branches];

        if ($this->annotations && $this->chance(4)) {
            $union['unevaluatedProperties'] = false;
        }

        if ($this->chance(8)) {
            $union['properties'] = ['y' => ['type' => 'integer']];
        }

        return $union;
    }

    /**
     * @param  array<string, mixed>  $defs
     * @return array<string, mixed>
     */
    private function constant(array &$defs, string|int|bool $value): array
    {
        return match ($this->pick(4)) {
            0 => ['enum' => [$value]],
            1 => $this->define($defs, 'tag'.md5(var_export($value, true)), ['const' => $value]),
            default => ['const' => $value],
        };
    }

    /**
     * @param  array<string, mixed>  $defs
     * @param  array<string, mixed>  $schema
     * @return array{'$ref': string}
     */
    private function define(array &$defs, string $name, array $schema): array
    {
        $defs[$name] = $schema;

        return ['$ref' => "#/\$defs/$name"];
    }

    private function object(int $depth): mixed
    {
        if ($this->chance(12)) {
            return [null, 5, 'a', [], new stdClass][$this->pick(5)];
        }

        $object = new stdClass;

        // Mostly the tag of some branch, sometimes none or a wrong one.
        foreach ([$this->used[$this->pick(count($this->used))], ...($this->chance(3) ? [$this->used[$this->pick(count($this->used))]] : [])] as [$name, $tag]) {
            if (! $this->chance(8)) {
                $object->{$name} = $this->chance(12) ? 'zz' : $tag;
            }
        }

        foreach (self::FIELDS as $field) {
            if (! $this->chance(5)) {
                continue;
            }

            $object->{$field} = match (true) {
                $this->chance(10) => null,
                $field === 'x' => $this->chance(6) ? 3 : 's',
                $field === 'y' => $this->chance(6) ? 's' : 3,
                $field === 'child' => $depth > 0 ? $this->object($depth - 1) : null,
                default => $depth > 0 ? [$this->object($depth - 1)] : [],
            };
        }

        if ($this->chance(10)) {
            $object->other = 1;
        }

        return $object;
    }

    /** @phpstan-impure */
    private function chance(int $oneIn): bool
    {
        return $this->random->getInt(1, $oneIn) === 1;
    }

    private function pick(int $count): int
    {
        return $this->random->getInt(0, $count - 1);
    }
}
