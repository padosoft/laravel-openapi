<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Invalid;

use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Agent;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusInput;

final class ScopedPublicEndpoint implements EndpointDefinition
{
    public static function define(): Endpoint
    {
        return new Endpoint(
            api: InvalidApi::class,
            id: 'invalid.scoped',
            method: 'GET',
            path: '/scoped',
            handler: GetStatusHandler::class,
            input: GetStatusInput::class,
            agent: Agent::read(),
            scopes: ['books:read'],
            access: Access::Public,
        );
    }
}
