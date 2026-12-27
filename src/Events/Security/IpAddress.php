<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

/**
 * Classifies IP addresses after the IANA special-purpose registries.
 *
 * For IPv6 only global unicast (2000::/3) can be public, which also refuses IPv4-mapped,
 * IPv4-compatible, NAT64, unique local, link-local and multicast addresses.
 */
final class IpAddress
{
    private const NOT_PUBLIC_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24', '192.88.99.0/24',
        '192.168.0.0/16', '192.175.48.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
        // Azure's platform address: public in form, internal in effect.
        '168.63.129.16/32',
    ];

    /** Special blocks inside 2000::/3: protocol assignments (Teredo among them), documentation, 6to4. */
    private const NOT_PUBLIC_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '2620:4f:8000::/48', '3fff::/20'];

    /** What a developer's machine or container network uses. Link-local, and so cloud metadata, is not here. */
    private const LOCAL = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7'];

    public static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (str_contains($address, ':')) {
            return self::in($address, ['2000::/3']) && ! self::in($address, self::NOT_PUBLIC_V6);
        }

        return ! self::in($address, self::NOT_PUBLIC_V4);
    }

    public static function isLocal(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && self::in($address, self::LOCAL)
            && ! self::in($address, ['fd00:ec2::254/128']);
    }

    /** @param list<string> $blocks */
    private static function in(string $address, array $blocks): bool
    {
        $bytes = (string) inet_pton($address);

        foreach ($blocks as $block) {
            [$network, $bits] = explode('/', $block);
            $network = (string) inet_pton($network);

            if (strlen($network) !== strlen($bytes)) {
                continue;
            }

            $whole = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;

            if (substr($bytes, 0, $whole) === substr($network, 0, $whole)
                && ($rest === 0 || (ord($bytes[$whole]) >> (8 - $rest)) === (ord($network[$whole]) >> (8 - $rest)))) {
                return true;
            }
        }

        return false;
    }
}
