<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Identity;

enum ActorKind: string
{
    case Person = 'person';
    case Service = 'service';
    case Agent = 'agent';
    case System = 'system';
}
