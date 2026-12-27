<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Http\PublicRequestContext;

interface NothingHandler
{
    public function handle(NothingInput $input, PublicRequestContext $context): NothingReply;
}
