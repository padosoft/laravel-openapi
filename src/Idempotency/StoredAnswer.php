<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

final readonly class StoredAnswer
{
    /** @param array<string, string> $headers */
    public function __construct(public int $status, public array $headers, public ?string $body) {}
}
