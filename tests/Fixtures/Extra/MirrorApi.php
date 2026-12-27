<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\ApiDefinition;
use Padosoft\OpenApi\Tests\Fixtures\Generated\LibraryApi;

/** A second API of the same application, with the same endpoint ids as the sample. */
final class MirrorApi implements ApiDefinition
{
    public static function define(): Api
    {
        return LibraryApi::define();
    }
}
