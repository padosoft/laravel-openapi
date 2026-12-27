<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use Closure;
use Padosoft\OpenApi\Definition\Api;
use stdClass;

/**
 * Estimates what validating a value would cost before it is done. In a schema that refers to itself
 * through a union, every level of the value can multiply the work: opis tries every branch, and each
 * branch goes down the whole value again. A few hundred bytes can then use all the memory.
 *
 * Two things are limited, for objects and lists and what is in them. How many times one value may be
 * checked: that is what doubles with the depth. And how many repeated checks there may be over the
 * whole value, a much larger number, so that many values beside each other are not refused.
 * A tagged union counts for nothing, as only one branch is checked (see `TaggedUnions`), and a schema
 * that does not refer to itself cannot grow like that.
 */
final class ComplexityGuard
{
    /** Repeated checks allowed over a whole value. */
    public const TOTAL = 100_000;

    /** @var array<string, bool> Whether a schema file leads back to itself. */
    private array $recursive = [];

    public function __construct(private readonly SchemaStore $schemas) {}

    /** True when validating would check one value more than `$limit` times, or repeat too much in all. */
    public function tooComplex(Api $api, string $file, mixed $value, int $limit, int $total = self::TOTAL): bool
    {
        $root = $this->schemas->document($api, $file);
        $follow = fn (string $reference, string $from): array => $this->schemas->reference($api, $reference, $from);
        $this->recursive[$api->schemaBase.$file] ??= $this->leadsBack($follow, $root, $file, [$file.'#' => true]);

        return $this->recursive[$api->schemaBase.$file] && $this->walk($follow, $api, $root, $file, $value, 1, $limit, $total);
    }

    /**
     * The same for a schema held in memory, whose references are all `#` or `#/…` into itself. Every
     * branch of a union counts: such a schema is validated as it is.
     */
    public function tooComplexFor(stdClass $schema, mixed $value, int $limit, int $total = self::TOTAL): bool
    {
        $follow = function (string $reference, string $from) use ($schema): array {
            $target = $schema;

            foreach (array_filter(explode('/', substr($reference, 1)), fn (string $part): bool => $part !== '') as $part) {
                $part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));
                $target = is_array($target) ? ($target[$part] ?? null) : ($target instanceof stdClass ? ($target->{$part} ?? null) : null);
            }

            // A reference that leads nowhere adds nothing to check.
            return [$target instanceof stdClass ? $target : new stdClass, $from];
        };

        return $this->leadsBack($follow, $schema, '', ['#' => true]) && $this->walk($follow, null, $schema, '', $value, 1, $limit, $total);
    }

    /**
     * Follows one way through the schemas. `$times` is how often the value is checked, `$left` what
     * remains of the total.
     *
     * @param  Closure(string, string): array{stdClass, string}  $follow
     */
    private function walk(Closure $follow, ?Api $api, stdClass $schema, string $file, mixed $value, int $times, int $limit, int &$left): bool
    {
        if (! ($value instanceof stdClass || is_array($value))) {
            return false;
        }

        $applied = [];
        $this->expand($follow, $api, $schema, $file, $value, $applied, 0);

        foreach ($value instanceof stdClass ? get_object_vars($value) : $value as $name => $member) {
            $children = [];

            foreach ($applied as [$other, $otherFile]) {
                foreach ($this->childSchemas($other, $value instanceof stdClass, $name) as $child) {
                    $children[] = [$child, $otherFile];
                }
            }

            $checks = $times * count($children);

            if ($checks > 1) {
                $left -= count($children);

                if ($checks > $limit || $left < 0) {
                    return true;
                }
            }

            if ($member instanceof stdClass || is_array($member)) {
                foreach ($children as [$child, $childFile]) {
                    if ($this->walk($follow, $api, $child, $childFile, $member, $checks, $limit, $left)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Collects the schemas that apply to this same value.
     *
     * @param  Closure(string, string): array{stdClass, string}  $follow
     * @param  stdClass|array<array-key, mixed>  $value
     * @param  list<array{stdClass, string}>  $applied
     */
    private function expand(Closure $follow, ?Api $api, stdClass $schema, string $file, stdClass|array $value, array &$applied, int $depth): void
    {
        // The bounds stop references that lead to each other without going into the value.
        if ($depth > 32 || count($applied) >= 256) {
            return;
        }

        $applied[] = [$schema, $file];

        if (is_string($reference = $schema->{'$ref'} ?? null)) {
            [$target, $targetFile] = $follow($reference, $file);
            $this->expand($follow, $api, $target, $targetFile, $value, $applied, $depth + 1);
        }

        $others = [];

        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            $branches = is_array($schema->{$keyword} ?? null) ? $schema->{$keyword} : [];
            $union = $api === null || $keyword === 'allOf' || $branches === [] ? null : $this->schemas->taggedUnion($api, $schema, $keyword, $file);

            if ($union !== null) {
                $branches = [$union->match($value)];
            }

            foreach ($branches as $branch) {
                if ($branch instanceof stdClass && $this->canApply($branch, $value)) {
                    $others[] = $branch;
                }
            }
        }

        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            $others[] = $schema->{$keyword} ?? null;
        }

        if ($value instanceof stdClass) {
            foreach (['dependentSchemas', 'dependencies'] as $keyword) {
                foreach ((array) ($schema->{$keyword} ?? []) as $name => $dependent) {
                    if (property_exists($value, (string) $name)) {
                        $others[] = $dependent;
                    }
                }
            }
        }

        foreach ($others as $other) {
            if ($other instanceof stdClass) {
                $this->expand($follow, $api, $other, $file, $value, $applied, $depth + 1);
            }
        }
    }

    /** False for a branch whose declared type the value does not have: it fails at once. */
    private function canApply(stdClass $branch, mixed $value): bool
    {
        $type = $branch->type ?? null;

        return $type === null || in_array($value instanceof stdClass ? 'object' : 'array', (array) $type, true);
    }

    /** @return list<stdClass> */
    private function childSchemas(stdClass $schema, bool $object, int|string $name): array
    {
        if ($object) {
            $found = [$schema->properties->{$name} ?? null];

            foreach ((array) ($schema->patternProperties ?? []) as $pattern => $child) {
                if (preg_match('~'.str_replace('~', '\~', (string) $pattern).'~u', (string) $name) === 1) {
                    $found[] = $child;
                }
            }

            if ($found === [null]) {
                $found = [$schema->additionalProperties ?? $schema->unevaluatedProperties ?? null];
            }
        } else {
            $found = [
                is_array($schema->prefixItems ?? null) ? ($schema->prefixItems[$name] ?? $schema->items ?? null) : ($schema->items ?? null),
                $schema->contains ?? null,
                $schema->unevaluatedItems ?? null,
            ];
        }

        return array_values(array_filter($found, fn (mixed $child): bool => $child instanceof stdClass));
    }

    /**
     * @param  Closure(string, string): array{stdClass, string}  $follow
     * @param  array<string, true>  $path  References followed to get here.
     */
    private function leadsBack(Closure $follow, mixed $node, string $file, array $path): bool
    {
        if ($node instanceof stdClass && is_string($reference = $node->{'$ref'} ?? null)) {
            [$target, $targetFile] = $follow($reference, $file);
            $key = $targetFile.'#'.(explode('#', $reference, 2)[1] ?? '');

            if (isset($path[$key]) || $this->leadsBack($follow, $target, $targetFile, $path + [$key => true])) {
                return true;
            }
        }

        foreach ($node instanceof stdClass ? get_object_vars($node) : (is_array($node) ? $node : []) as $name => $child) {
            // Definitions count only where something refers to them.
            if ($name !== '$defs' && $this->leadsBack($follow, $child, $file, $path)) {
                return true;
            }
        }

        return false;
    }
}
