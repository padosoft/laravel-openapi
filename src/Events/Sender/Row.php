<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use UnexpectedValueException;

/**
 * Typed reading of database rows, which drivers return as strings or numbers.
 *
 * @internal
 */
final class Row
{
    /** @param array<array-key, mixed> $row */
    public static function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        return is_numeric($value) ? (int) $value : throw new UnexpectedValueException("Column $column is not a number.");
    }

    /** @param array<array-key, mixed> $row */
    public static function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : throw new UnexpectedValueException("Column $column is not a string.");
    }
}
