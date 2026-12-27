<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Agent;
use Padosoft\OpenApi\Definition\Deprecation;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;

/** A deprecation with a link to read more, which the generator does not write. */
final class DeprecatedEndpoint implements EndpointDefinition
{
    public static function define(): Endpoint
    {
        return new Endpoint(
            api: ExtraApi::class,
            id: 'extra.old',
            method: 'GET',
            path: '/old',
            handler: NothingHandler::class,
            input: NothingInput::class,
            agent: Agent::read(),
            responses: [204 => null],
            deprecation: new Deprecation(since: '2026-06-01', link: 'https://example.org/changes'),
            access: Access::Public,
        );
    }
}
