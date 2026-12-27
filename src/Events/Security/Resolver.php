<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

interface Resolver
{
    /** @return list<string> every IPv4 and IPv6 address of the host */
    public function resolve(string $host): array;
}
