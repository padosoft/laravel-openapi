<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Testing;

use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Routing\ApiRoutes;
use PHPUnit\Framework\Assert;

/** `assertMatchesApi()` for test cases. */
trait AssertsApi
{
    /**
     * The answer is one the endpoint declares: status, media type, body and headers.
     *
     * @param  TestResponse<*>  $response
     * @param  class-string<EndpointDefinition>|null  $definition  Read from the matched route when null.
     */
    public function assertMatchesApi(TestResponse $response, ?string $definition = null): void
    {
        if ($definition === null) {
            $route = $response->baseRequest?->route();
            $definition = $route instanceof Route ? ApiRoutes::definitionOf($route) : null;
        }

        Assert::assertNotNull($definition, 'The request did not reach an API route. Name the endpoint.');

        $contract = Container::getInstance()->make(ApiContract::class);
        $failures = $contract->failures($definition::define(), $response->baseResponse);

        Assert::assertSame([], $failures, "The answer does not match the API:\n".implode("\n", $failures));
    }
}
