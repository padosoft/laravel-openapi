<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

/** What one call can change. */
final readonly class CallOptions
{
    /**
     * @param  array<string, string>  $headers
     * @param  string|null  $idempotencyKey  Give it to repeat one action safely. Without it each call gets a new one. Refused where the endpoint takes none.
     * @param  float|null  $timeout  Seconds for the whole call, retries included.
     */
    public function __construct(
        public array $headers = [],
        public ?string $idempotencyKey = null,
        public ?float $timeout = null,
    ) {}
}
