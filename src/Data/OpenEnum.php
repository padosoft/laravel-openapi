<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

/** A text with some known values. Values that are not known are kept, never refused. */
abstract readonly class OpenEnum
{
    final private function __construct(public string $value) {}

    /** @return list<string> */
    abstract public static function known(): array;

    final public static function from(string $value): static
    {
        return new static($value);
    }

    final public function is(string $value): bool
    {
        return $this->value === $value;
    }

    final public function isKnown(): bool
    {
        return in_array($this->value, static::known(), true);
    }
}
