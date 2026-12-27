<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use Padosoft\OpenApi\Definition\Api;
use stdClass;

/**
 * Removes from an answer every field that its schema does not declare. A field is kept when the
 * schema says nothing about the object's fields (a free object) or allows additional ones.
 *
 * A branch of a union that cannot hold the value declares nothing. When no branch can, the answer is
 * wrong, and only what every branch declares is kept: a field of one branch could be a secret that
 * the others do not have.
 *
 * Unions that nothing decides are tried in every combination, which doubles with each of them. Past
 * a limit for the whole answer only what is declared outside them is kept, at every depth below.
 */
final class SchemaPruner
{
    private const COMBINATIONS = 4096;

    /** How many more combinations may be tried for this answer. */
    private int $combinations = self::COMBINATIONS;

    /** @var array<string, bool> Whether a schema can hold an object, for the answer being pruned. */
    private array $held = [];

    /** @var array<string, mixed> What was made of an object under a set of schemas. */
    private array $pruned = [];

    public function __construct(private readonly SchemaStore $schemas) {}

    public function prune(Api $api, string $file, mixed $value): mixed
    {
        // Object ids are only unique while their objects live.
        $this->held = $this->pruned = [];
        $this->combinations = self::COMBINATIONS;

        try {
            return $this->value($api, [[$this->schemas->document($api, $file), $file]], $value);
        } finally {
            $this->held = $this->pruned = [];
        }
    }

    /**
     * @param  list<array{stdClass, string}>  $schemas  Schemas that describe this value, with their files.
     * @param  bool  $closed  Whether only fields that are declared are kept, also where nothing says which there are.
     */
    private function value(Api $api, array $schemas, mixed $value, bool $closed = false): mixed
    {
        if (! $value instanceof stdClass && ! is_array($value)) {
            return $value;
        }

        // Branches that are tried one by one lead to the same values again, at every level.
        $key = $value instanceof stdClass
            ? spl_object_id($value).($closed ? '!' : ':').implode(',', array_map(fn (array $entry): string => spl_object_id($entry[0]).' '.$entry[1], $schemas))
            : null;

        if ($key !== null && array_key_exists($key, $this->pruned)) {
            return $this->pruned[$key];
        }

        $flat = [];
        $open = [];

        foreach ($schemas as [$schema, $file]) {
            $this->flatten($api, $schema, $file, $value, $flat, $open, []);
        }

        $result = $this->choose($api, $flat, $open, [], $value, $closed) ?? $this->shape($api, $flat, $value, true);

        if ($key !== null) {
            $this->pruned[$key] = $result;
        }

        return $result;
    }

    /**
     * Prunes once for each branch of the unions that nothing decides, and keeps what all agree on.
     * Null when there are too many combinations to try.
     *
     * @param  list<array{stdClass, string}>  $flat
     * @param  list<array{string, list<stdClass>, string}>  $open  The key, branches and file of each such union.
     * @param  array<string, true>  $done
     * @param  stdClass|array<array-key, mixed>  $value
     */
    private function choose(Api $api, array $flat, array $open, array $done, stdClass|array $value, bool $closed): mixed
    {
        $union = array_shift($open);

        if ($union === null) {
            return $this->combinations-- > 0 ? $this->shape($api, $flat, $value, $closed) : null;
        }

        [$key, $branches, $file] = $union;
        $done[$key] = true;
        $result = null;

        foreach ($branches as $branch) {
            $with = $flat;
            $rest = $open;
            $this->flatten($api, $branch, $file, $value, $with, $rest, $done);
            $one = $this->choose($api, $with, $rest, $done, $value, $closed);

            if ($one === null) {
                return null;
            }

            $result = $result === null ? $one : $this->common($result, $one);
        }

        return $result;
    }

    private function common(mixed $first, mixed $second): mixed
    {
        if ($first instanceof stdClass && $second instanceof stdClass) {
            $result = new stdClass;

            foreach (get_object_vars($first) as $name => $member) {
                if (property_exists($second, (string) $name)) {
                    $result->{$name} = $this->common($member, $second->{$name});
                }
            }

            return $result;
        }

        if (is_array($first) && is_array($second)) {
            return array_map(fn (mixed $one, mixed $other): mixed => $this->common($one, $other), $first, $second);
        }

        return $first;
    }

    /**
     * @param  list<array{stdClass, string}>  $flat
     * @param  stdClass|array<array-key, mixed>  $value
     */
    private function shape(Api $api, array $flat, stdClass|array $value, bool $closed): mixed
    {
        // Branches of a union can lead to the same schema. Keeping each once stops the list from
        // doubling at every level of a union that refers to itself.
        $unique = [];

        foreach ($flat as $entry) {
            $unique[spl_object_id($entry[0]).' '.$entry[1]] = $entry;
        }

        $flat = array_values($unique);

        if (is_array($value)) {
            $result = [];

            foreach ($value as $index => $item) {
                $items = [];

                foreach ($flat as [$schema, $file]) {
                    $at = is_array($schema->prefixItems ?? null) ? ($schema->prefixItems[$index] ?? $schema->items ?? null) : ($schema->items ?? null);

                    if ($at instanceof stdClass) {
                        $items[] = [$at, $file];
                    }
                }

                $result[$index] = $this->value($api, $items, $item, $closed);
            }

            return $result;
        }

        $result = new stdClass;

        foreach (get_object_vars($value) as $name => $member) {
            $declared = [];
            $additional = [];
            $open = false;
            $shaped = false;

            foreach ($flat as [$schema, $file]) {
                if (isset($schema->properties->{$name}) && $schema->properties->{$name} instanceof stdClass) {
                    $declared[] = [$schema->properties->{$name}, $file];
                } elseif (isset($schema->properties) && array_key_exists($name, (array) $schema->properties)) {
                    $open = true;
                }

                foreach ((array) ($schema->patternProperties ?? []) as $pattern => $child) {
                    if (preg_match('~'.str_replace('~', '\~', (string) $pattern).'~u', (string) $name) === 1) {
                        $child instanceof stdClass ? $declared[] = [$child, $file] : $open = true;
                    }
                }

                $extra = $schema->additionalProperties ?? null;

                if ($extra instanceof stdClass) {
                    $additional[] = [$extra, $file];
                }

                $open = $open || $extra === true;
                $shaped = $shaped || $extra === false || isset($schema->properties) || isset($schema->patternProperties);
            }

            $children = $declared !== [] ? $declared : $additional;

            if ($children === [] && ! $open && ($shaped || $closed)) {
                continue;
            }

            $result->{$name} = $this->value($api, $children, $member, $closed);
        }

        return $result;
    }

    /**
     * Collects the schemas that declare something about this value.
     *
     * @param  stdClass|array<array-key, mixed>  $value
     * @param  list<array{stdClass, string}>  $flat
     * @param  list<array{string, list<stdClass>, string}>  $open
     * @param  array<string, true>  $done  Unions that are being tried already.
     */
    private function flatten(Api $api, stdClass $schema, string $file, stdClass|array $value, array &$flat, array &$open, array $done, int $depth = 0): void
    {
        if ($depth > 16) {
            return;
        }

        $flat[] = [$schema, $file];
        $applying = [];

        if (isset($schema->{'$ref'}) && is_string($schema->{'$ref'})) {
            [$target, $targetFile] = $this->schemas->reference($api, $schema->{'$ref'}, $file);
            $this->flatten($api, $target, $targetFile, $value, $flat, $open, $done, $depth + 1);
        }

        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            $branches = [];

            foreach (is_array($schema->{$keyword} ?? null) ? $schema->{$keyword} : [] as $branch) {
                if ($branch instanceof stdClass) {
                    $branches[] = $branch;
                }
            }

            if ($keyword !== 'allOf' && $branches !== []) {
                $matched = $this->schemas->taggedUnion($api, $schema, $keyword, $file)?->match($value);
                $able = $matched !== null
                    ? [$matched]
                    : array_values(array_filter($branches, fn (stdClass $branch): bool => $this->holds($api, $branch, $file, $value)));

                if ($able === []) {
                    $kind = $value instanceof stdClass ? 'object' : 'array';
                    $able = array_values(array_filter($branches, fn (stdClass $branch): bool => ! isset($branch->type) || in_array($kind, (array) $branch->type, true)));
                    $key = spl_object_id($schema).' '.$keyword;

                    if (count($able) > 1) {
                        if (! isset($done[$key])) {
                            $open[] = [$key, $able, $file];
                        }

                        continue;
                    }
                }

                $branches = $able;
            }

            $applying = [...$applying, ...$branches];
        }

        if ($value instanceof stdClass) {
            foreach (['dependentSchemas', 'dependencies'] as $keyword) {
                foreach ((array) ($schema->{$keyword} ?? []) as $name => $dependent) {
                    if (property_exists($value, (string) $name)) {
                        $applying[] = $dependent;
                    }
                }
            }
        }

        $condition = $schema->{'if'} ?? null;

        if ($condition !== null) {
            $met = $condition instanceof stdClass ? $this->schemas->satisfies($api, $condition, $file, $value) : $condition !== false;
            // What the `if` declares counts only when it is met.
            array_push($applying, ...($met ? [$condition, $schema->{'then'} ?? null] : [$schema->{'else'} ?? null]));
        }

        foreach ($applying as $other) {
            if ($other instanceof stdClass) {
                $this->flatten($api, $other, $file, $value, $flat, $open, $done, $depth + 1);
            }
        }
    }

    /**
     * Whether the value would fit the schema once its unknown fields are gone. Only what tells the
     * branches of a union apart is looked at: types, constants, choices and the fields there are.
     */
    private function holds(Api $api, mixed $schema, string $file, mixed $value, int $depth = 0): bool
    {
        if (! $schema instanceof stdClass) {
            return $schema !== false;
        }

        if ($depth > 64) {
            return true;
        }

        if (! $value instanceof stdClass) {
            return $this->fits($api, $schema, $file, $value, $depth);
        }

        return $this->held[spl_object_id($schema).' '.spl_object_id($value)] ??= $this->fits($api, $schema, $file, $value, $depth);
    }

    private function fits(Api $api, stdClass $schema, string $file, mixed $value, int $depth): bool
    {
        if (isset($schema->type) && ! $this->typed((array) $schema->type, $value)) {
            return false;
        }

        $allowed = property_exists($schema, 'const') ? [$schema->const] : ($schema->enum ?? null);

        if (is_array($allowed) && ($value === null || is_scalar($value))) {
            $found = false;

            foreach ($allowed as $choice) {
                $found = $found || ($value === null ? $choice === null : is_scalar($choice) && TaggedUnion::same($choice, $value));
            }

            if (! $found) {
                return false;
            }
        }

        if (is_string($schema->{'$ref'} ?? null)) {
            [$target, $targetFile] = $this->schemas->reference($api, $schema->{'$ref'}, $file);

            if (! $this->holds($api, $target, $targetFile, $value, $depth + 1)) {
                return false;
            }
        }

        foreach (is_array($schema->allOf ?? null) ? $schema->allOf : [] as $part) {
            if (! $this->holds($api, $part, $file, $value, $depth + 1)) {
                return false;
            }
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            $branches = $schema->{$keyword} ?? null;

            if (is_array($branches) && $branches !== [] && ! $this->holdsAny($api, $branches, $file, $value, $depth)) {
                return false;
            }
        }

        if (is_array($value)) {
            foreach ($value as $index => $item) {
                $at = is_array($schema->prefixItems ?? null) ? ($schema->prefixItems[$index] ?? $schema->items ?? null) : ($schema->items ?? null);

                if ($at !== null && ! $this->holds($api, $at, $file, $item, $depth + 1)) {
                    return false;
                }
            }
        }

        return ! $value instanceof stdClass || $this->members($api, $schema, $file, $value, $depth);
    }

    /** @param array<array-key, mixed> $branches */
    private function holdsAny(Api $api, array $branches, string $file, mixed $value, int $depth): bool
    {
        foreach ($branches as $branch) {
            if ($this->holds($api, $branch, $file, $value, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function members(Api $api, stdClass $schema, string $file, stdClass $value, int $depth): bool
    {
        foreach (is_array($schema->required ?? null) ? $schema->required : [] as $name) {
            if (is_string($name) && ! property_exists($value, $name)) {
                return false;
            }
        }

        $properties = (array) ($schema->properties ?? []);
        $patterns = (array) ($schema->patternProperties ?? []);

        foreach (get_object_vars($value) as $name => $member) {
            // With patterns, which schema a further field has is not looked into.
            $at = $properties[$name] ?? ($patterns === [] ? ($schema->additionalProperties ?? null) : null);

            // A field that is refused here is removed, not a reason to refuse the branch.
            if ($at instanceof stdClass && ! $this->holds($api, $at, $file, $member, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<array-key, mixed> $types */
    private function typed(array $types, mixed $value): bool
    {
        $type = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => floor($value) === $value ? 'integer' : 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };

        return in_array($type, $types, true) || ($type === 'integer' && in_array('number', $types, true));
    }
}
