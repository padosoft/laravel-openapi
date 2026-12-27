<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Support;

use stdClass;

/**
 * A second referee for the few keywords of `RandomUnions`, written after JSON Schema 2020-12: only
 * a schema that succeeds says which properties it evaluated. Opis 2.6.3 also keeps those of failed
 * branches, so it cannot judge `unevaluatedProperties` alone.
 */
final readonly class ReferenceValidator
{
    public function __construct(private stdClass $root) {}

    public function accepts(mixed $value): bool
    {
        return $this->evaluate($this->root, $value) !== null;
    }

    /** @return ?array<array-key, true> The properties the schema evaluated; null when the value is refused. */
    private function evaluate(stdClass $schema, mixed $value): ?array
    {
        $seen = [];

        if (isset($schema->type) && ! $this->typed((array) $schema->type, $value)) {
            return null;
        }

        if (property_exists($schema, 'const') && $schema->const !== $value) {
            return null;
        }

        if (is_array($schema->enum ?? null) && ! in_array($value, $schema->enum, true)) {
            return null;
        }

        $all = is_array($schema->allOf ?? null) ? $schema->allOf : [];

        if (is_string($schema->{'$ref'} ?? null)) {
            $definitions = (array) ($this->root->{'$defs'} ?? []);
            $all[] = $definitions[substr($schema->{'$ref'}, strlen('#/$defs/'))];
        }

        foreach ($all as $part) {
            $result = $part instanceof stdClass ? $this->evaluate($part, $value) : null;

            if ($result === null) {
                return null;
            }

            $seen += $result;
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (! is_array($schema->{$keyword} ?? null)) {
                continue;
            }

            $passed = [];

            foreach ($schema->{$keyword} as $branch) {
                $result = $branch instanceof stdClass ? $this->evaluate($branch, $value) : null;

                if ($result !== null) {
                    $passed[] = $result;
                }
            }

            if ($passed === [] || ($keyword === 'oneOf' && count($passed) > 1)) {
                return null;
            }

            foreach ($passed as $result) {
                $seen += $result;
            }
        }

        if (is_array($value) && ($schema->items ?? null) instanceof stdClass) {
            foreach ($value as $item) {
                if ($this->evaluate($schema->items, $item) === null) {
                    return null;
                }
            }
        }

        return $value instanceof stdClass ? $this->members($schema, $value, $seen) : $seen;
    }

    /**
     * @param  array<array-key, true>  $seen
     * @return ?array<array-key, true>
     */
    private function members(stdClass $schema, stdClass $value, array $seen): ?array
    {
        foreach (is_array($schema->required ?? null) ? $schema->required : [] as $name) {
            if (is_string($name) && ! property_exists($value, $name)) {
                return null;
            }
        }

        $properties = (array) ($schema->properties ?? []);

        foreach (get_object_vars($value) as $name => $member) {
            $property = $properties[$name] ?? null;

            if ($property instanceof stdClass) {
                if ($this->evaluate($property, $member) === null) {
                    return null;
                }

                $seen[$name] = true;
            } elseif (($schema->additionalProperties ?? null) === false) {
                return null;
            }
        }

        if (($schema->unevaluatedProperties ?? null) === false && array_diff_key(get_object_vars($value), $seen) !== []) {
            return null;
        }

        return $seen;
    }

    /** @param array<array-key, mixed> $types */
    private function typed(array $types, mixed $value): bool
    {
        $type = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };

        return in_array($type, $types, true);
    }
}
