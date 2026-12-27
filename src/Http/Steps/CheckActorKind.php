<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Problems\Problems;

/** Refuses kinds of actor the endpoint is not for, whatever scopes they hold. */
final class CheckActorKind implements Step
{
    public function handle(Exchange $exchange, Closure $next): Answer
    {
        // A public endpoint may have no caller; anywhere else a missing one is a fault.
        $kind = ($exchange->isPublic() ? $exchange->actor : $exchange->actor())?->kind;
        $actors = $exchange->endpoint->actors;

        if (($actors !== null && ! in_array($kind, $actors, true))
            || ($kind === ActorKind::Agent && ! $exchange->endpoint->agent->expose)) {
            throw Problems::forbidden('This action is not open to this kind of caller.');
        }

        return $next($exchange);
    }
}
