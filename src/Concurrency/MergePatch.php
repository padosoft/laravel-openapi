<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Concurrency;

use stdClass;

/**
 * JSON Merge Patch (RFC 7396) on decoded JSON, where objects are `stdClass`.
 * A member set to null is removed; a member that is absent is left as it is.
 */
final class MergePatch
{
    public static function apply(mixed $target, mixed $patch): mixed
    {
        if (! $patch instanceof stdClass) {
            return $patch;
        }

        $result = $target instanceof stdClass ? clone $target : new stdClass;

        foreach (get_object_vars($patch) as $name => $value) {
            if ($value === null) {
                unset($result->{$name});
            } else {
                $result->{$name} = self::apply($result->{$name} ?? null, $value);
            }
        }

        return $result;
    }
}
