<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use Closure;

/** One step of a request. Replace a step by binding its class name to another implementation. */
interface Step
{
    /** @param Closure(Exchange): Answer $next */
    public function handle(Exchange $exchange, Closure $next): Answer;
}
