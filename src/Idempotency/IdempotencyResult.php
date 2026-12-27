<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

final readonly class IdempotencyResult
{
    public function __construct(public StoredAnswer $answer, public bool $replayed) {}
}
