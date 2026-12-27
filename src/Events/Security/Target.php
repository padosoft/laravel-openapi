<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

/** An address that was checked, together with the only IP addresses it may be connected to. */
final readonly class Target
{
    /**
     * @param  string  $url  the canonical URL, which is both requested and signed
     * @param  non-empty-list<string>  $addresses
     */
    public function __construct(
        public string $url,
        public string $scheme,
        public string $host,
        public int $port,
        public array $addresses,
    ) {}
}
