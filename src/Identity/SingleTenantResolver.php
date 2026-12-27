<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Identity;

use Illuminate\Http\Request;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Definition\Endpoint;

/** Default for applications without tenants. */
final class SingleTenantResolver implements TenantResolver
{
    public function resolve(Request $request, Actor $actor, Endpoint $endpoint): Tenant
    {
        return new Tenant('default');
    }
}
