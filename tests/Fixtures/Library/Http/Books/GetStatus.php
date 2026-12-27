<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Padosoft\OpenApi\Http\PublicRequestContext;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\CatalogStatus;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;

final class GetStatus implements GetStatusHandler
{
    public function __construct(private readonly Books $books) {}

    public function handle(GetStatusInput $input, PublicRequestContext $context): GetStatusReply
    {
        return GetStatusReply::ok(new CatalogStatus($this->books->query()->count(), $context->actor?->id));
    }
}
