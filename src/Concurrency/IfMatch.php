<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Concurrency;

/** A parsed `If-Match` header (RFC 9110, 13.1.1). */
final readonly class IfMatch
{
    /** @param list<string> $strongTags Quoted tags. Weak tags are dropped: they never match here. */
    private function __construct(public bool $any, public array $strongTags, public string $header) {}

    /** Null when the header is not a valid `If-Match` value. */
    public static function parse(string $header): ?self
    {
        $value = trim($header, " \t");

        if ($value === '*') {
            return new self(true, [], $value);
        }

        $tag = '(?:W/)?"[\x21\x23-\x7E\x80-\xFF]*"';

        if (preg_match('~^[ \t,]*'.$tag.'(?:[ \t]*,[ \t,]*'.$tag.')*[ \t,]*$~', $value) !== 1) {
            return null;
        }

        preg_match_all('~(W/)?("[\x21\x23-\x7E\x80-\xFF]*")~', $value, $matches, PREG_SET_ORDER);

        $strong = [];

        foreach ($matches as $match) {
            if ($match[1] === '') {
                $strong[] = $match[2];
            }
        }

        return new self(false, $strong, $value);
    }

    /** Strong comparison. `*` matches any existing record. */
    public function matches(string $entityTag): bool
    {
        return $this->any || in_array($entityTag, $this->strongTags, true);
    }
}
