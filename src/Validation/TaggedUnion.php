<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use stdClass;

/** A union whose branches are told apart by the value of one field, so at most one of them can fit. */
final readonly class TaggedUnion
{
    /**
     * @param  list<array{string|int|float|bool, stdClass}>  $branches  The tag of each branch, and the branch.
     * @param  bool  $nullable  Whether the union has a `null` branch too.
     */
    public function __construct(public string $tag, public array $branches, public bool $nullable) {}

    /** The only branch that can fit the value; null when its tag names none. */
    public function match(mixed $value): ?stdClass
    {
        if (! $value instanceof stdClass || ! property_exists($value, $this->tag)) {
            return null;
        }

        foreach ($this->branches as [$tag, $branch]) {
            if (self::same($tag, $value->{$this->tag})) {
                return $branch;
            }
        }

        return null;
    }

    /** Equality as JSON Schema sees it: 1 and 1.0 are the same number, and neither is `true`. */
    public static function same(string|int|float|bool $tag, mixed $value): bool
    {
        return is_int($tag) || is_float($tag)
            ? (is_int($value) || is_float($value)) && $tag == $value
            : $tag === $value;
    }
}
