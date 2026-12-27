<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use InvalidArgumentException;
use Padosoft\OpenApi\Data\Data;
use Padosoft\OpenApi\Data\Serializer;

/**
 * Writes the parts of a request the way the wire has them.
 *
 * @internal
 */
final class Encode
{
    /** @return array<mixed> The fields that are set, by their name on the wire. */
    public static function fields(?Data $data): array
    {
        return $data === null ? [] : get_object_vars(Decode::record((new Serializer)->toWire($data)));
    }

    public static function json(mixed $body): string
    {
        return json_encode((new Serializer)->toWire($body), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function path(string $path, ?Data $params): string
    {
        $values = self::fields($params);

        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($values, $path): string {
            $text = self::text($values[$match[1]] ?? null) ?? '';

            // A URL resolves `.` and `..`, even encoded, so the request would reach another endpoint.
            if ($text === '' || $text === '.' || $text === '..') {
                throw new InvalidArgumentException("The path parameter \"{$match[1]}\" of $path needs a value other than \"\", \".\" and \"..\".");
            }

            return rawurlencode($text);
        }, $path);
    }

    /** @param  array<mixed>  $values  A list repeats its name. */
    public static function query(array $values): string
    {
        $parts = [];

        foreach ($values as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $text = self::text($item);

                if ($text !== null) {
                    $parts[] = rawurlencode((string) $name).'='.rawurlencode($text);
                }
            }
        }

        return $parts === [] ? '' : '?'.implode('&', $parts);
    }

    public static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => throw new InvalidArgumentException('A path, query or header value must be a single value.'),
        };
    }
}
