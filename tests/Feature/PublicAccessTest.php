<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use LogicException;
use Padosoft\OpenApi\Contracts\ActionPolicy;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Policy\Action;
use Padosoft\OpenApi\Policy\PolicyDecision;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Tests\Fixtures\Extra\ClosedPublicEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetStatus\GetStatusEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Invalid\ScopedPublicEndpoint;
use Padosoft\OpenApi\Tests\TestCase;

final class PublicAccessTest extends TestCase
{
    public function test_nobody_needs_to_sign_in(): void
    {
        $this->book();

        $response = $this->api()->actingAs(null)->call(GetStatusEndpoint::class);

        $response->assertOk()->assertExactJson(['books' => 1, 'caller' => null]);
        $this->assertMatchesApi($response);
    }

    public function test_a_caller_with_credentials_is_recognised(): void
    {
        $this->api()->call(GetStatusEndpoint::class)->assertOk()->assertJsonPath('caller', 'usr_1');
    }

    public function test_neither_tenant_nor_policy_is_asked(): void
    {
        $this->application()->instance(TenantResolver::class, new class implements TenantResolver
        {
            public function resolve(Request $request, Actor $actor, Endpoint $endpoint): Tenant
            {
                throw new LogicException('A public endpoint has no tenant.');
            }
        });
        $this->application()->instance(ActionPolicy::class, new class implements ActionPolicy
        {
            public function decide(Actor $actor, Action $action): PolicyDecision
            {
                throw new LogicException('A public endpoint has no policy.');
            }
        });

        $this->api()->actingAs(null)->call(GetStatusEndpoint::class)->assertOk();
        $this->api()->actingAs(self::agent())->call(GetStatusEndpoint::class)->assertOk();
    }

    public function test_a_recognised_agent_is_refused_where_agents_are_closed_out(): void
    {
        Route::prefix('extra')->group(function (): void {
            ApiRoutes::add(ClosedPublicEndpoint::class);
        });

        $this->api()->actingAs(null)->call(ClosedPublicEndpoint::class)->assertOk();
        $this->api()->actingAs(self::agent())->call(ClosedPublicEndpoint::class)->assertForbidden();
    }

    public function test_other_endpoints_still_need_sign_in(): void
    {
        $this->raw('GET', '/v1/books/status')->assertOk();
        $this->raw('GET', '/v1/books')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
    }

    public function test_a_public_endpoint_that_restricts_callers_is_not_served_and_check_says_why(): void
    {
        Route::prefix('bad')->group(function (): void {
            ApiRoutes::add(ScopedPublicEndpoint::class);
        });

        $this->api()->call(ScopedPublicEndpoint::class)->assertStatus(500)->assertJsonPath('code', 'internal_error');

        $this->assertSame(1, Artisan::call('openapi:check', ['--json' => true]));
        $this->assertStringContainsString('public_access_conflict', Artisan::output());
    }
}
