<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use Padosoft\OpenApi\Definition\Api;
use RuntimeException;
use stdClass;

/**
 * Recognises tagged unions, and rewrites them so that only the branch the tag names is checked.
 * Without this every branch is tried, which in a union that refers to itself doubles the work at
 * every level.
 *
 * A union is tagged when every branch, apart from one `{"type": "null"}`, takes objects only and
 * requires the same field with its own `const` (or `enum` of one value), directly or through `$ref`
 * and `allOf`. Then `anyOf` and `oneOf` both mean: the branch of the tag, and no other.
 */
final class TaggedUnions
{
    /** Keywords of a schema that hold one schema, a list of them, or a map of them. */
    private const ONE = ['items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains', 'propertyNames', 'unevaluatedProperties', 'unevaluatedItems'];

    private const LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    private const MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /** The mark of the schema that reports a tag which names no branch. */
    public const MARK = 'x-openapi-tag';

    /** @var array<string, ?TaggedUnion> */
    private array $found = [];

    public function __construct(private readonly SchemaStore $schemas) {}

    /** The union under `anyOf` or `oneOf` of a schema held by the file, if it is tagged. */
    public function of(Api $api, stdClass $node, string $keyword, string $file): ?TaggedUnion
    {
        $key = spl_object_id($node).' '.$keyword;

        if (! array_key_exists($key, $this->found)) {
            $this->found[$key] = $this->detect($api, $node->{$keyword} ?? null, $file);
        }

        return $this->found[$key];
    }

    /** The schema as the validator gets it. The one given stays as it is. */
    public function rewrite(Api $api, mixed $node, string $file): mixed
    {
        if (! $node instanceof stdClass) {
            return $node;
        }

        $result = clone $node;

        if (is_string($node->{'$ref'} ?? null)) {
            $result->{'$ref'} = $this->moved($api, $node->{'$ref'}, $file);
        }

        foreach (self::ONE as $keyword) {
            if (($node->{$keyword} ?? null) instanceof stdClass) {
                $result->{$keyword} = $this->rewrite($api, $node->{$keyword}, $file);
            }
        }

        foreach (self::LISTS as $keyword) {
            if (is_array($node->{$keyword} ?? null)) {
                $result->{$keyword} = array_map(fn (mixed $child): mixed => $this->rewrite($api, $child, $file), $node->{$keyword});
            }
        }

        foreach (self::MAPS as $keyword) {
            if (($node->{$keyword} ?? null) instanceof stdClass) {
                $result->{$keyword} = (object) array_map(fn (mixed $child): mixed => $this->rewrite($api, $child, $file), (array) $node->{$keyword});
            }
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            $union = isset($node->{$keyword}) ? $this->of($api, $node, $keyword, $file) : null;

            if ($union === null) {
                continue;
            }

            $result->{"x-$keyword"} = $result->{$keyword};
            unset($result->{$keyword});
            $all = is_array($result->allOf ?? null) ? $result->allOf : [];

            foreach ($union->branches as [$tag, $branch]) {
                $all[] = (object) [
                    'if' => (object) ['type' => 'object', 'required' => [$union->tag], 'properties' => (object) [$union->tag => (object) ['const' => $tag]]],
                    'then' => $this->rewrite($api, $branch, $file),
                ];
            }

            // Fails, once and at the tag, when the value names no branch.
            $all[] = (object) [
                'type' => $union->nullable ? ['object', 'null'] : 'object',
                'required' => [$union->tag],
                'properties' => (object) [$union->tag => (object) ['enum' => array_column($union->branches, 0)]],
                self::MARK => $union->tag,
            ];
            $result->allOf = $all;
        }

        return $result;
    }

    private function detect(Api $api, mixed $branches, string $file): ?TaggedUnion
    {
        if (! is_array($branches)) {
            return null;
        }

        $objects = [];
        $nulls = 0;

        try {
            foreach ($branches as $branch) {
                if (! $branch instanceof stdClass) {
                    return null;
                }

                if (($branch->type ?? null) === 'null' && array_diff(array_keys((array) $branch), ['type', 'title', 'description', '$comment']) === []) {
                    $nulls++;

                    continue;
                }

                $facts = ['object' => false, 'required' => [], 'consts' => []];
                $this->gather($api, $branch, $file, $facts, 0);

                if (! $facts['object']) {
                    return null;
                }

                $objects[] = [$branch, $facts];
            }
        } catch (RuntimeException) {
            // A reference of a form that is not followed here: leave the union to the validator.
            return null;
        }

        if (count($objects) < 2 || $nulls > 1) {
            return null;
        }

        foreach ($objects[0][1]['required'] as $name => $true) {
            $tagged = [];

            foreach ($objects as [$branch, $facts]) {
                $values = $facts['consts'][$name] ?? [];

                if (! isset($facts['required'][$name]) || count($values) !== 1) {
                    continue 2;
                }

                foreach ($tagged as [$other]) {
                    if (TaggedUnion::same($other, $values[0])) {
                        continue 3;
                    }
                }

                $tagged[] = [$values[0], $branch];
            }

            return new TaggedUnion((string) $name, $tagged, $nulls === 1);
        }

        return null;
    }

    /**
     * What every value of a branch must have: all of `allOf` and `$ref` apply together.
     *
     * @param  array{object: bool, required: array<array-key, true>, consts: array<array-key, list<string|int|float|bool>>}  $facts
     */
    private function gather(Api $api, stdClass $schema, string $file, array &$facts, int $depth): void
    {
        if ($depth > 16) {
            return;
        }

        $facts['object'] = $facts['object'] || (array) ($schema->type ?? []) === ['object'];

        foreach (is_array($schema->required ?? null) ? $schema->required : [] as $name) {
            if (is_string($name)) {
                $facts['required'][$name] = true;
            }
        }

        foreach ((array) ($schema->properties ?? []) as $name => $property) {
            $value = $property instanceof stdClass ? $this->constant($api, $property, $file, 0) : null;

            if ($value !== null && ! in_array($value, $facts['consts'][$name] ?? [], true)) {
                $facts['consts'][$name][] = $value;
            }
        }

        if (is_string($schema->{'$ref'} ?? null)) {
            [$target, $targetFile] = $this->schemas->reference($api, $schema->{'$ref'}, $file);
            $this->gather($api, $target, $targetFile, $facts, $depth + 1);
        }

        foreach (is_array($schema->allOf ?? null) ? $schema->allOf : [] as $part) {
            if ($part instanceof stdClass) {
                $this->gather($api, $part, $file, $facts, $depth + 1);
            }
        }
    }

    /** The one text, number or boolean the schema allows; null when it allows more. */
    private function constant(Api $api, stdClass $schema, string $file, int $depth): string|int|float|bool|null
    {
        $value = null;

        if (property_exists($schema, 'const')) {
            $value = $schema->const;
        } elseif (is_array($schema->enum ?? null) && count($schema->enum) === 1) {
            $value = $schema->enum[0];
        } elseif ($depth < 8 && is_string($schema->{'$ref'} ?? null)) {
            [$target, $targetFile] = $this->schemas->reference($api, $schema->{'$ref'}, $file);

            return $this->constant($api, $target, $targetFile, $depth + 1);
        }

        return is_scalar($value) ? $value : null;
    }

    /**
     * The rewrite moves the branches of a tagged union to `x-anyOf` or `x-oneOf`. A reference that
     * points into them, from this file or another, has to follow.
     */
    private function moved(Api $api, string $reference, string $file): string
    {
        [$target, $fragment] = explode('#', $reference, 2) + [1 => ''];

        if (! str_contains($fragment, 'anyOf') && ! str_contains($fragment, 'oneOf')) {
            return $reference;
        }

        $targetFile = $target === '' ? $file : str_replace($api->schemaBase, '', $target);
        $node = $this->schemas->document($api, $targetFile);
        $parts = explode('/', $fragment);

        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }

            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));

            if (($name === 'anyOf' || $name === 'oneOf') && $node instanceof stdClass && isset($node->{$name})
                && $this->of($api, $node, $name, $targetFile) !== null) {
                $parts[$index] = "x-$name";
            }

            $node = is_array($node) ? ($node[$name] ?? null) : ($node instanceof stdClass ? ($node->{$name} ?? null) : null);
        }

        return $target.'#'.implode('/', $parts);
    }
}
