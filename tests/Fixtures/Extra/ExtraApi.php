<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\ApiDefinition;

/** Endpoints the sample does not have, such as one with a recursive body. */
final class ExtraApi implements ApiDefinition
{
    public static function define(): Api
    {
        return new Api(
            title: 'Extra',
            version: '1',
            modelVersion: 1,
            errorTypeBase: 'https://example.org/problems/',
            schemaBase: 'https://openapi.invalid/extra/',
            schemaDirectory: __DIR__.'/json-schemas',
            endpoints: [DeprecatedEndpoint::class, TreeEndpoint::class],
        );
    }
}
