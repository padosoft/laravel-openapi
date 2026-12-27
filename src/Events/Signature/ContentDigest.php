<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use Padosoft\OpenApi\Events\StructuredFields\ByteSequence;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\MalformedField;
use Padosoft\OpenApi\Events\StructuredFields\Parser;

/** Content-Digest of RFC 9530, with the two algorithms it registers as active. */
final class ContentDigest
{
    private const ALGORITHMS = ['sha-256' => 'sha256', 'sha-512' => 'sha512'];

    public static function of(string $body, string $algorithm = 'sha-256'): string
    {
        return $algorithm.'=:'.base64_encode(hash(self::ALGORITHMS[$algorithm] ?? 'sha256', $body, true)).':';
    }

    /** True when the field has at least one supported digest and every supported one matches. */
    public static function matches(string $field, string $body): bool
    {
        try {
            $members = Parser::dictionary($field);
        } catch (MalformedField) {
            return false;
        }

        $checked = false;

        foreach (self::ALGORITHMS as $name => $hash) {
            $member = $members[$name] ?? null;

            if ($member === null) {
                continue;
            }

            if (! $member instanceof Item
                || ! $member->value instanceof ByteSequence
                || ! hash_equals(hash($hash, $body, true), $member->value->bytes)) {
                return false;
            }

            $checked = true;
        }

        return $checked;
    }
}
