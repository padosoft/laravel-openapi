<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

use stdClass;

/** The same request gives the same text, whatever the order of object members. */
final class Fingerprint
{
    public static function of(mixed $value): string
    {
        return hash('sha256', json_encode(self::sorted($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function sorted(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sorted(...), $value);
        }

        if (! $value instanceof stdClass) {
            return $value;
        }

        $members = get_object_vars($value);
        ksort($members, SORT_STRING);

        return (object) array_map(self::sorted(...), $members);
    }
}
