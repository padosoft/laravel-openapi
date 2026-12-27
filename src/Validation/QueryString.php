<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

/**
 * Reads a raw query string. PHP's own parsing keeps only the last of a repeated name and turns
 * brackets into arrays, so it cannot be used.
 */
final class QueryString
{
    /** @return array<array-key, list<string>> Values in order, by name. */
    public static function parse(string $query): array
    {
        $result = [];

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $result[urldecode($name)][] = urldecode($value);
        }

        return $result;
    }
}
