<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

final readonly class VerifiedSignature
{
    public function __construct(public string $keyId, public int $created) {}
}
