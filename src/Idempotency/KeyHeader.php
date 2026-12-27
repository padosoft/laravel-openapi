<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

/**
 * Reads the `Idempotency-Key` header. The draft writes the key as a String of RFC 8941, quoted;
 * a key without quotes is accepted too, and both forms are the same key.
 */
final class KeyHeader
{
    public const MAX_LENGTH = 255;

    private const QUOTED = '/^"((?:[\x20\x21\x23-\x5B\x5D-\x7E]|\\\\["\\\\])*)"$/D';

    /** Visible ASCII: no spaces and no quotes. */
    private const PLAIN = '/^[\x21\x23-\x7E]+$/D';

    /** Null when the value is neither form, or the key is empty or longer than 255 characters. */
    public static function parse(string $header): ?string
    {
        $header = trim($header, " \t");

        if (preg_match(self::QUOTED, $header, $match) === 1) {
            $value = (string) preg_replace('/\\\\(["\\\\])/', '$1', $match[1]);
        } elseif (preg_match(self::PLAIN, $header) === 1) {
            $value = $header;
        } else {
            return null;
        }

        return $value === '' || strlen($value) > self::MAX_LENGTH ? null : $value;
    }
}
