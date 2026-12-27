<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

/** Implemented by the generated reply of each endpoint, which has one named constructor per status. */
interface Reply
{
    public function answer(): Answer;
}
