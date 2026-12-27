<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use Closure;
use Padosoft\OpenApi\Data\Data;
use Padosoft\OpenApi\Data\Hydrator;
use Padosoft\OpenApi\Data\OpenEnum;
use stdClass;
use UnexpectedValueException;

/**
 * Turns decoded JSON into the types a generated client promises. Fields it does not know are
 * ignored, so a server may add some. A value of another type throws.
 */
final class Decode
{
    /**
     * @template T of Data
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function object(string $class, mixed $value): Data
    {
        return (new Hydrator)->hydrate($class, self::record($value));
    }

    public static function record(mixed $value): stdClass
    {
        return $value instanceof stdClass ? $value : self::fail('an object', $value);
    }

    public static function string(mixed $value): string
    {
        return is_string($value) ? $value : self::fail('a string', $value);
    }

    public static function int(mixed $value): int
    {
        if (is_float($value) && floor($value) === $value && abs($value) < 9.2e18) {
            return (int) $value;
        }

        return is_int($value) ? $value : self::fail('an integer', $value);
    }

    public static function float(mixed $value): float
    {
        return is_int($value) || is_float($value) ? (float) $value : self::fail('a number', $value);
    }

    public static function bool(mixed $value): bool
    {
        return is_bool($value) ? $value : self::fail('a boolean', $value);
    }

    /**
     * @template T of OpenEnum
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function enum(string $class, mixed $value): OpenEnum
    {
        return $class::from(self::string($value));
    }

    /**
     * @template T
     *
     * @param  Closure(mixed): T  $item
     * @return list<T>
     */
    public static function listOf(mixed $value, Closure $item): array
    {
        return is_array($value) ? array_map($item, array_values($value)) : self::fail('an array', $value);
    }

    /**
     * @template T
     *
     * @param  Closure(mixed): T  $item
     * @return array<string, T> PHP keeps a key of digits as a number, whatever the type says.
     */
    public static function mapOf(mixed $value, Closure $item): array
    {
        $result = [];

        foreach (get_object_vars(self::record($value)) as $key => $entry) {
            $result[(string) $key] = $item($entry);
        }

        return $result;
    }

    /**
     * @template T
     *
     * @param  Closure(mixed): T  $decode
     * @return T|null
     */
    public static function nullable(mixed $value, Closure $decode): mixed
    {
        return $value === null ? null : $decode($value);
    }

    private static function fail(string $expected, mixed $value): never
    {
        throw new UnexpectedValueException("Expected $expected, found ".get_debug_type($value).'.');
    }
}
