<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

use Padosoft\OpenApi\Contracts\ActionPolicy;
use Padosoft\OpenApi\Definition\Effect;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\ActorKind;

/** Scopes are already checked. Agents need a person for every write; everyone else is allowed. */
final class DefaultActionPolicy implements ActionPolicy
{
    public function decide(Actor $actor, Action $action): PolicyDecision
    {
        if ($actor->kind === ActorKind::Agent && $action->effect === Effect::Write) {
            return PolicyDecision::askPerson('default.agent_write');
        }

        return PolicyDecision::allow('default.scopes');
    }
}
