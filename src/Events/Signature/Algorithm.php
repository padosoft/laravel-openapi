<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

enum Algorithm: string
{
    case Ed25519 = 'ed25519';
    case HmacSha256 = 'hmac-sha256';
}
