<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Data\Data;
use Padosoft\OpenApi\Definition\Agent;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;

/** `books.create` again, in the other API. */
final class MirrorCreateBookEndpoint implements EndpointDefinition
{
    public static function define(): Endpoint
    {
        /** @var array{api: class-string<MirrorApi>, id: string, method: string, path: string, handler: class-string, input: class-string<Data>, agent: Agent} $same */
        $same = ['api' => MirrorApi::class] + get_object_vars(CreateBookEndpoint::define());

        return new Endpoint(...$same);
    }
}
