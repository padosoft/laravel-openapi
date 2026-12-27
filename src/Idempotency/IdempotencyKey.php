<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

/** A key, scoped by who sent it and where. */
final readonly class IdempotencyKey
{
    public function __construct(
        public string $tenant,
        public string $actor,
        public string $api,
        public string $endpoint,
        public string $value,
    ) {}

    public function hash(): string
    {
        return hash('sha256', (string) json_encode([$this->tenant, $this->actor, $this->api, $this->endpoint, $this->value], JSON_THROW_ON_ERROR));
    }
}
