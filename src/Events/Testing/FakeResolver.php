<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Testing;

use Padosoft\OpenApi\Events\Security\Resolver;

/** Name resolution from a fixed table, so that tests never ask the network. */
final class FakeResolver implements Resolver
{
    /** @param array<string, list<string>> $hosts */
    public function __construct(private array $hosts = []) {}

    /** @param list<string> $addresses */
    public function set(string $host, array $addresses): void
    {
        $this->hosts[$host] = $addresses;
    }

    public function resolve(string $host): array
    {
        return $this->hosts[$host] ?? [];
    }
}
