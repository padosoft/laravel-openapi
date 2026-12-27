<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Agent;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\LibraryApi;

/** Public, but for people: the sample API has no such endpoint. */
final class ClosedPublicEndpoint implements EndpointDefinition
{
    public static function define(): Endpoint
    {
        return new Endpoint(
            api: LibraryApi::class,
            id: 'extra.closed',
            method: 'GET',
            path: '/closed',
            handler: GetStatusHandler::class,
            input: GetStatusInput::class,
            agent: Agent::closed('For people.'),
            responses: [200 => 'CatalogStatus.json'],
            access: Access::Public,
        );
    }
}
