<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Identity;

use Illuminate\Http\Request;
use Padosoft\OpenApi\Contracts\ActorResolver;

/** Default until the application binds its own resolver: nobody is signed in. */
final class DenyAllActorResolver implements ActorResolver
{
    public function resolve(Request $request): ?Actor
    {
        return null;
    }
}
