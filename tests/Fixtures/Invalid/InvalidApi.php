<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Invalid;

use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\ApiDefinition;

/** An API that breaks a rule on purpose. */
final class InvalidApi implements ApiDefinition
{
    public static function define(): Api
    {
        return new Api(
            title: 'Invalid',
            version: '1',
            modelVersion: 1,
            errorTypeBase: 'https://example.org/problems/',
            schemaBase: 'https://openapi.invalid/invalid/',
            schemaDirectory: __DIR__.'/../Generated/json-schemas',
            endpoints: [ScopedPublicEndpoint::class],
        );
    }
}
