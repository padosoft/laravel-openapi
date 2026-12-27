<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

/**
 * Decides whether a URL typed by a customer may be called.
 *
 * Only https to public addresses. The addresses returned are the only ones the transport may
 * connect to, so a name that changes its answer later cannot redirect the request.
 */
final readonly class EndpointGuard
{
    public function __construct(private Resolver $resolver, private bool $allowLocalTargetsInDevelopment = false) {}

    /**
     * @throws UnsafeTarget
     * @throws UnresolvableTarget
     */
    public function inspect(string $url): Target
    {
        $parsed = CanonicalUrl::parse($url)
            ?? throw new UnsafeTarget('not a plain http(s) URL without user info or fragment');
        $scheme = $parsed->scheme;

        if ($scheme !== 'https' && ! $this->allowLocalTargetsInDevelopment) {
            throw new UnsafeTarget('https is required');
        }

        $addresses = $this->addresses($parsed->host);

        foreach ($addresses as $address) {
            $public = IpAddress::isPublic($address);
            $local = $this->allowLocalTargetsInDevelopment && IpAddress::isLocal($address);

            if (! $public && ! $local) {
                throw new UnsafeTarget('the host is not a public address');
            }

            if ($scheme !== 'https' && ! $local) {
                throw new UnsafeTarget('https is required');
            }
        }

        return new Target($parsed->url, $scheme, $parsed->host, $parsed->port, $addresses);
    }

    /** @return non-empty-list<string> */
    private function addresses(string $host): array
    {
        if (str_starts_with($host, '[')) {
            return [substr($host, 1, -1)];
        }

        $labels = explode('.', $host);

        if (strlen($host) > 253 || in_array('', $labels, true)) {
            throw new UnsafeTarget('bad host name');
        }

        // "2130706433", "0x7f.1" and "0177.0.0.1" are all 127.0.0.1 to some resolvers.
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/D', $labels[count($labels) - 1]) === 1) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                ? [$host]
                : throw new UnsafeTarget('an IP address must be written as four decimal numbers');
        }

        if (! $this->allowLocalTargetsInDevelopment && $labels[count($labels) - 1] === 'localhost') {
            throw new UnsafeTarget('the host is not a public address');
        }

        $addresses = $this->resolver->resolve($host);

        return $addresses === [] ? throw new UnresolvableTarget('the host has no address') : $addresses;
    }
}
