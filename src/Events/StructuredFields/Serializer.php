<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/** Serialiser for Structured Field Values, following RFC 9651 section 4.1. */
final class Serializer
{
    /** @param array<string, Item|InnerList> $members */
    public static function dictionary(array $members): string
    {
        $out = [];

        foreach ($members as $key => $member) {
            $out[] = self::key($key).match (true) {
                $member instanceof Item && $member->value === true => self::parameters($member->parameters),
                $member instanceof Item => '='.self::item($member),
                default => '='.self::innerList($member),
            };
        }

        return implode(', ', $out);
    }

    public static function innerList(InnerList $list): string
    {
        return '('.implode(' ', array_map(self::item(...), $list->items)).')'.self::parameters($list->parameters);
    }

    public static function item(Item $item): string
    {
        return self::bare($item->value).self::parameters($item->parameters);
    }

    /** @param array<string, int|float|string|bool|Token|ByteSequence|Date|DisplayString> $parameters */
    private static function parameters(array $parameters): string
    {
        $out = '';

        foreach ($parameters as $key => $value) {
            $out .= ';'.self::key($key).($value === true ? '' : '='.self::bare($value));
        }

        return $out;
    }

    private static function key(string $key): string
    {
        return preg_match('/^[a-z*][a-z0-9_\-.*]*$/D', $key) === 1 ? $key : throw new MalformedField('Bad key.');
    }

    private static function bare(int|float|string|bool|Token|ByteSequence|Date|DisplayString $value): string
    {
        return match (true) {
            is_int($value) => self::integer($value),
            is_float($value) => self::decimal($value),
            is_string($value) => self::string($value),
            is_bool($value) => $value ? '?1' : '?0',
            $value instanceof Token => preg_match('/^[A-Za-z*][A-Za-z0-9!#$%&\'*+\-.^_`|~:\/]*$/D', $value->value) === 1
                ? $value->value
                : throw new MalformedField('Bad token.'),
            $value instanceof ByteSequence => ':'.base64_encode($value->bytes).':',
            $value instanceof Date => '@'.self::integer($value->timestamp),
            $value instanceof DisplayString => '%"'.preg_replace_callback(
                '/[^\x20-\x21\x23-\x24\x26-\x7e]/',
                static fn (array $m): string => '%'.bin2hex($m[0]),
                $value->value,
            ).'"',
        };
    }

    private static function integer(int $value): string
    {
        return abs($value) <= 999_999_999_999_999 ? (string) $value : throw new MalformedField('Integer too long.');
    }

    private static function decimal(float $value): string
    {
        $rounded = round($value, 3, PHP_ROUND_HALF_EVEN);

        if (abs($rounded) >= 1_000_000_000_000) {
            throw new MalformedField('Decimal too long.');
        }

        $text = rtrim(number_format($rounded, 3, '.', ''), '0');

        return str_ends_with($text, '.') ? $text.'0' : $text;
    }

    private static function string(string $value): string
    {
        return preg_match('/^[\x20-\x7e]*$/D', $value) === 1
            ? '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"']).'"'
            : throw new MalformedField('A string must be printable ASCII.');
    }
}
