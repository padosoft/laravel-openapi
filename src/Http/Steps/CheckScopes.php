<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Problems\ExceptionMapper;
use Padosoft\OpenApi\Problems\Problems;

final class CheckScopes implements Step
{
    public function __construct(private readonly ExceptionMapper $mapper) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $required = $exchange->endpoint->scopes;

        if ($required === []) {
            return $next($exchange);
        }

        $missing = array_values(array_diff($required, $exchange->actor()->scopes));

        if ($missing !== []) {
            throw Problems::forbidden('Missing scope: '.implode(', ', $missing).'.', $missing, $this->mapper->challenge(), $required);
        }

        return $next($exchange);
    }
}
