<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Problems\Problems;

final class ResolveTenant implements Step
{
    public function __construct(private readonly TenantResolver $tenants) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        if ($exchange->isPublic()) {
            return $next($exchange);
        }

        $exchange->tenant = $this->tenants->resolve($exchange->request, $exchange->actor(), $exchange->endpoint)
            ?? throw Problems::notFound();

        return $next($exchange);
    }
}
