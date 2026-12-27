<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Agent;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;

/** Anyone may send it a tree: unions that refer to themselves, and plain nesting. */
final class TreeEndpoint implements EndpointDefinition
{
    public static function define(): Endpoint
    {
        return new Endpoint(
            api: ExtraApi::class,
            id: 'extra.tree',
            method: 'POST',
            path: '/tree',
            handler: NothingHandler::class,
            input: NothingInput::class,
            agent: Agent::closed('For the test.'),
            bodySchema: 'Tree.json',
            bodyRequired: true,
            responses: [204 => null],
            access: Access::Public,
        );
    }
}
