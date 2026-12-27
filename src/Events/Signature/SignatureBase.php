<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use Padosoft\OpenApi\Events\StructuredFields\InnerList;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\Serializer;

/**
 * The signature base of RFC 9421 section 2.5 for requests.
 *
 * Supported components: @method, @target-uri, @authority, @path and plain header fields.
 * Component parameters are not supported, and a signature that uses one is refused.
 */
final class SignatureBase
{
    /** Returns null when the base cannot be built, which means the signature cannot be valid. */
    public static function build(SignedRequest $request, InnerList $input): ?string
    {
        $base = '';
        $seen = [];

        foreach ($input->items as $component) {
            $name = $component->value;

            if (! is_string($name) || $component->parameters !== [] || isset($seen[$name])) {
                return null;
            }

            $seen[$name] = true;
            $value = self::value($request, $name);

            if ($value === null || preg_match('/[^\x20-\x7e\t]/', $value) === 1
                || preg_match('/^[\x21-\x7e]+$/D', $name) !== 1) {
                return null;
            }

            $base .= Serializer::item(new Item($name)).': '.$value."\n";
        }

        return $base.'"@signature-params": '.Serializer::innerList($input);
    }

    private static function value(SignedRequest $request, string $name): ?string
    {
        if (! str_starts_with($name, '@')) {
            return $name === strtolower($name) ? $request->header($name) : null;
        }

        if ($name === '@method') {
            return $request->method;
        }

        if ($name === '@target-uri') {
            return $request->targetUri;
        }

        if (preg_match('~^([a-z][a-z0-9+.-]*)://([^/?#]+)([^?#]*)~i', $request->targetUri, $uri) !== 1) {
            return null;
        }

        $authority = strtolower($uri[2]);
        $default = strtolower($uri[1]) === 'https' ? ':443' : ':80';

        return match ($name) {
            '@authority' => str_ends_with($authority, $default) ? substr($authority, 0, -strlen($default)) : $authority,
            '@path' => $uri[3] === '' ? '/' : $uri[3],
            default => null,
        };
    }
}
