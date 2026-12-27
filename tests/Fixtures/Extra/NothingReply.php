<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Reply;

final class NothingReply implements Reply
{
    public function answer(): Answer
    {
        return Answer::noContent();
    }
}
