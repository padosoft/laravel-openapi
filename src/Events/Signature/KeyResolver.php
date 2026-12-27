<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

interface KeyResolver
{
    public function find(string $keyId): ?VerificationKey;
}
