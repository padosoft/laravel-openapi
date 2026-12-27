<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Contracts\TenantResolver;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Events\EventsServiceProvider;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Testing\FakeProposalGateway;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookHandler;
use Padosoft\OpenApi\Tests\TestCase;

final class CommandsTest extends TestCase
{
    /** @return list<string> */
    private function codes(): array
    {
        Artisan::call('openapi:check', ['--json' => true]);
        /** @var list<array{code: string, severity: string}> $findings */
        $findings = json_decode(trim(Artisan::output()), true);

        return array_values(array_unique(array_map(fn (array $finding): string => $finding['code'], $findings)));
    }

    public function test_check_passes_for_a_complete_application(): void
    {
        $this->api();
        $this->application()->instance(ProposalGateway::class, new FakeProposalGateway);

        $this->assertSame(0, Artisan::call('openapi:check'));
        $this->assertStringContainsString('The API can be served.', Artisan::output());
    }

    public function test_check_warns_about_the_default_tenant_until_the_configuration_says_so(): void
    {
        $this->assertContains('tenant_resolver_default', $this->codes());

        config(['openapi.single_tenant' => true]);
        $this->assertNotContains('tenant_resolver_default', $this->codes());

        config(['openapi.single_tenant' => false]);
        $this->application()->bind(TenantResolver::class, fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(Request $request, Actor $actor, Endpoint $endpoint): Tenant
            {
                return new Tenant('org');
            }
        });
        $this->assertNotContains('tenant_resolver_default', $this->codes());
    }

    public function test_check_warns_when_old_keys_are_never_deleted(): void
    {
        $this->assertContains('idempotency_prune_not_scheduled', $this->codes());

        app(Schedule::class)->command('openapi:prune')->daily();
        $this->assertNotContains('idempotency_prune_not_scheduled', $this->codes());
    }

    public function test_check_says_nothing_about_events_that_are_not_used(): void
    {
        $this->assertSame([], array_intersect(['webhook_relay_not_scheduled', 'events_prune_not_scheduled'], $this->codes()));
    }

    public function test_check_warns_when_webhooks_are_not_relayed_or_pruned(): void
    {
        $this->application()->register(EventsServiceProvider::class);
        $this->assertSame([], array_intersect(['webhook_relay_not_scheduled', 'events_prune_not_scheduled'], $this->codes()));

        // A database of its own: the real table differs from run to run and has keys pointing at it.
        config([
            'database.connections.probe' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'openapi-events.database.connection' => 'probe',
        ]);
        Schema::connection('probe')->create('openapi_webhook_endpoints', fn (Blueprint $table) => $table->boolean('active'));
        DB::connection('probe')->table('openapi_webhook_endpoints')->insert(['active' => true]);
        $codes = $this->codes();
        $this->assertContains('webhook_relay_not_scheduled', $codes);
        $this->assertContains('events_prune_not_scheduled', $codes);

        app(Schedule::class)->command('openapi-events:relay')->everyMinute();
        app(Schedule::class)->command('openapi-events:prune')->daily();
        $this->assertSame([], array_intersect(['webhook_relay_not_scheduled', 'events_prune_not_scheduled'], $this->codes()));
    }

    public function test_check_warns_a_receiver_that_never_prunes(): void
    {
        $this->application()->register(EventsServiceProvider::class);
        Route::post('/hooks', fn (): string => '')->middleware('openapi.webhook:default');

        $codes = $this->codes();
        $this->assertContains('events_prune_not_scheduled', $codes);
        $this->assertNotContains('webhook_relay_not_scheduled', $codes);
    }

    public function test_check_finds_what_is_missing(): void
    {
        $this->assertSame(['actor_resolver_not_bound', 'proposal_gateway_not_bound'], array_values(array_diff(
            $this->codes(),
            ['tenant_resolver_default', 'idempotency_prune_not_scheduled'],
        )));

        $this->api();
        config(['openapi.subjects' => [], 'openapi.handlers' => []]);
        $codes = $this->codes();
        $this->assertContains('handler_not_found', $codes);
        $this->assertContains('subject_resolver_missing', $codes);
        $this->assertSame(1, Artisan::call('openapi:check'));

        $this->application()->bind(GetBookHandler::class, \stdClass::class);
        $this->assertContains('handler_wrong_type', $this->codes());
    }

    public function test_routes_are_listed(): void
    {
        $this->assertSame(0, Artisan::call('openapi:routes', ['--json' => true]));
        /** @var list<array{method: string, path: string, id: string, handler: string, agent: string}> $rows */
        $rows = json_decode(trim(Artisan::output()), true);

        $this->assertCount(8, $rows);
        $this->assertSame(['method' => 'GET', 'path' => '/v1/books', 'id' => 'books.list', 'handler' => 'found'], array_slice($rows[0], 0, 4));
        $this->assertContains('closed', array_column($rows, 'agent'));
        $this->assertSame(0, Artisan::call('openapi:routes'));
        $this->assertStringContainsString('books.lend', Artisan::output());
    }

    public function test_the_configuration_can_be_cached(): void
    {
        $config = require __DIR__.'/../../config/openapi.php';

        $this->assertSame($config, eval('return '.var_export($config, true).';'));
    }
}
