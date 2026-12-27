<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

/**
 * The one form of a webhook address that is signed and verified: that of the WHATWG URL
 * parser, which is what a JavaScript receiver sees.
 *
 * This is about spelling only. Whether an address may be called is EndpointGuard's question.
 */
final readonly class CanonicalUrl
{
    private const PATTERN = '~^(https?)://(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._\-]+)(?::([0-9]{1,5}))?((?:/(?:[A-Za-z0-9\-._\~!$&\'()*+,;=:@/]|%[0-9A-Fa-f]{2})*)?)((?:\?(?:[A-Za-z0-9\-._\~!$&\'()*+,;=:@/?]|%[0-9A-Fa-f]{2})*)?)$~Di';

    private function __construct(public string $scheme, public string $host, public int $port, public string $url) {}

    /** Null unless it is a plain http(s) URL without user info or fragment. */
    public static function parse(string $url): ?self
    {
        if (strlen($url) > 2048 || preg_match(self::PATTERN, $url, $match) !== 1) {
            return null;
        }

        [, $scheme, $host, $port, $path, $query] = $match;
        $scheme = strtolower($scheme);
        $host = strtolower($host);
        $default = $scheme === 'https' ? 443 : 80;
        $number = $port === '' ? $default : (int) $port;

        if ($host[0] === '[') {
            $address = substr($host, 1, -1);
            $bytes = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($address);
            $address = $bytes === false ? false : inet_ntop($bytes);

            if ($address === false) {
                return null;
            }

            $host = "[$address]";
        }

        if ($number < 1 || $number > 65535) {
            return null;
        }

        // Dot segments are resolved, and "'" is escaped in the query.
        $canonical = $scheme.'://'.$host.($number === $default ? '' : ':'.$number)
            .self::resolveDotSegments($path).($query === '?' ? '' : str_replace("'", '%27', $query));

        return new self($scheme, $host, $number, $canonical);
    }

    /** "." and "..", also with a dot written "%2e"; an empty path becomes "/". */
    private static function resolveDotSegments(string $path): string
    {
        $segments = explode('/', substr($path, 1));
        $last = count($segments) - 1;
        $kept = [];

        foreach ($segments as $index => $segment) {
            $dots = str_ireplace('%2e', '.', $segment);

            if ($dots !== '.' && $dots !== '..') {
                $kept[] = $segment;

                continue;
            }

            if ($dots === '..') {
                array_pop($kept);
            }

            // At the end, the slash before it stays.
            if ($index === $last) {
                $kept[] = '';
            }
        }

        return '/'.implode('/', $kept);
    }
}
