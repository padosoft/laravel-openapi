<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

/** The system resolver, plus a DNS query for IPv6 addresses. */
final class SystemResolver implements Resolver
{
    public function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        set_error_handler(static fn (): bool => true);

        try {
            $records = dns_get_record($host, DNS_AAAA) ?: [];
        } finally {
            restore_error_handler();
        }

        foreach ($records as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }
}
