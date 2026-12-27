<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Testing;

use Illuminate\Http\Request;
use Padosoft\OpenApi\Contracts\ActorResolver;
use Padosoft\OpenApi\Identity\Actor;

/** Signs every request in as one actor, or as nobody. */
final readonly class FakeActorResolver implements ActorResolver
{
    public function __construct(private ?Actor $actor = null) {}

    public function resolve(Request $request): ?Actor
    {
        return $this->actor;
    }
}
