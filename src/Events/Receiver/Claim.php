<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

enum Claim: string
{
    case New = 'new';
    case Duplicate = 'duplicate';
}
