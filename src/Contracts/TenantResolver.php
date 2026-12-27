<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Contracts;

use Illuminate\Http\Request;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;

interface TenantResolver
{
    /** Null means the tenant does not exist or the actor may not see it: the answer is 404. */
    public function resolve(Request $request, Actor $actor, Endpoint $endpoint): ?Tenant;
}
