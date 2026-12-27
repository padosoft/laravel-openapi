<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

enum Verdict: string
{
    case Allow = 'allow';
    case AskPerson = 'ask';
    case Deny = 'deny';
}
