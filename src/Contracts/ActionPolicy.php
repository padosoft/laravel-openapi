<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Contracts;

use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Policy\Action;
use Padosoft\OpenApi\Policy\PolicyDecision;

interface ActionPolicy
{
    public function decide(Actor $actor, Action $action): PolicyDecision;
}
