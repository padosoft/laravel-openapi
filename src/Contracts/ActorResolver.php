<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Contracts;

use Illuminate\Http\Request;
use Padosoft\OpenApi\Identity\Actor;

interface ActorResolver
{
    /** Null means there are no valid credentials: the answer is 401. */
    public function resolve(Request $request): ?Actor;
}
