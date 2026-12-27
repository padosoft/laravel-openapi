<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Concurrency;

use InvalidArgumentException;

/** The `ETag` of a record with a revision number: `"r7"`. */
final class EntityTag
{
    public static function fromRevision(int|string $revision): string
    {
        $value = 'r'.$revision;

        // RFC 9110 etagc: visible characters except the double quote.
        if (preg_match('/^[\x21\x23-\x7E]+$/', $value) !== 1) {
            throw new InvalidArgumentException('A revision may only hold visible ASCII characters without quotes.');
        }

        return '"'.$value.'"';
    }
}
