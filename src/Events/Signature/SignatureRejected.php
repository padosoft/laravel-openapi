<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use RuntimeException;

final class SignatureRejected extends RuntimeException
{
    public function __construct(public readonly Rejection $reason, public readonly ?string $keyId = null)
    {
        parent::__construct('The webhook signature was rejected: '.$reason->value);
    }
}
