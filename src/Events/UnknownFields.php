<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use stdClass;

/**
 * Removes the fields of event data that the schema does not know, so that a newer sender can
 * talk to an older receiver.
 *
 * A field is kept when any branch of allOf, anyOf, oneOf, if, then or else knows it, and every
 * field is kept where additionalProperties is true or a schema. Only local "#/..." references
 * are followed.
 */
final class UnknownFields
{
    private const MAX_DEPTH = 64;

    /** @var list<string> */
    private array $dropped = [];

    private function __construct(private readonly stdClass $root) {}

    /** @return array{0: stdClass|null, 1: list<string>} the cleaned data and the dropped paths */
    public static function drop(?stdClass $data, stdClass $schema): array
    {
        if ($data === null) {
            return [null, []];
        }

        $filter = new self($schema);
        $clean = $filter->clean($data, [$schema], 'data', 0);

        return [$clean instanceof stdClass ? $clean : $data, $filter->dropped];
    }

    /** @param array<int, stdClass> $schemas */
    private function clean(mixed $value, array $schemas, string $path, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH || (! $value instanceof stdClass && ! is_array($value))) {
            return $value;
        }

        // Each subschema once, by object id: in a recursive union the branches lead to the same
        // ones again and again, and repeating them would double the list at every level.
        $all = [];

        foreach ($schemas as $schema) {
            $this->expand($schema, $all, 0);
        }

        if (is_array($value)) {
            foreach ($value as $index => $item) {
                $subs = [];

                foreach ($all as $schema) {
                    $prefix = $schema->prefixItems ?? null;
                    $sub = is_array($prefix) && isset($prefix[$index]) ? $prefix[$index] : ($schema->items ?? null);

                    if ($sub instanceof stdClass) {
                        $subs[spl_object_id($sub)] = $sub;
                    }
                }

                $value[$index] = $this->clean($item, $subs, "$path.$index", $depth + 1);
            }

            return $value;
        }

        $declares = false;
        $open = false;

        foreach ($all as $schema) {
            $declares = $declares || isset($schema->properties) || isset($schema->patternProperties)
                || ($schema->additionalProperties ?? null) === false;

            foreach (['additionalProperties', 'unevaluatedProperties'] as $keyword) {
                $extra = $schema->{$keyword} ?? null;
                $open = $open || $extra === true || $extra instanceof stdClass;
            }
        }

        $clean = new stdClass;

        foreach (get_object_vars($value) as $name => $item) {
            $name = (string) $name;
            $subs = [];
            $known = false;

            foreach ($all as $schema) {
                $properties = $schema->properties ?? null;

                if ($properties instanceof stdClass && property_exists($properties, $name)) {
                    $known = true;

                    if ($properties->{$name} instanceof stdClass) {
                        $subs[spl_object_id($properties->{$name})] = $properties->{$name};
                    }
                }

                $patterns = $schema->patternProperties ?? null;

                foreach ($patterns instanceof stdClass ? get_object_vars($patterns) : [] as $pattern => $sub) {
                    if (preg_match('~'.str_replace('~', '\~', (string) $pattern).'~u', $name) === 1) {
                        $known = true;

                        if ($sub instanceof stdClass) {
                            $subs[spl_object_id($sub)] = $sub;
                        }
                    }
                }
            }

            if (! $known && $declares && ! $open) {
                $this->dropped[] = "$path.$name";

                continue;
            }

            if (! $known) {
                foreach ($all as $schema) {
                    if (($schema->additionalProperties ?? null) instanceof stdClass) {
                        $subs[spl_object_id($schema->additionalProperties)] = $schema->additionalProperties;
                    }
                }
            }

            $clean->{$name} = $this->clean($item, $subs, "$path.$name", $depth + 1);
        }

        return $clean;
    }

    /** @param array<int, stdClass> $into */
    private function expand(stdClass $schema, array &$into, int $depth): void
    {
        if ($depth > 16 || isset($into[spl_object_id($schema)])) {
            return;
        }

        $into[spl_object_id($schema)] = $schema;
        $next = [$schema->if ?? null, $schema->then ?? null, $schema->else ?? null];

        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (is_array($schema->{$keyword} ?? null)) {
                array_push($next, ...array_values($schema->{$keyword}));
            }
        }

        $reference = $schema->{'$ref'} ?? null;

        if (is_string($reference) && ($reference === '#' || str_starts_with($reference, '#/'))) {
            $target = $this->root;

            foreach (array_slice(explode('/', $reference), 1) as $part) {
                $part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));
                $target = $target instanceof stdClass ? ($target->{$part} ?? null) : null;
            }

            $next[] = $target;
        }

        foreach ($next as $sub) {
            if ($sub instanceof stdClass) {
                $this->expand($sub, $into, $depth + 1);
            }
        }
    }
}
