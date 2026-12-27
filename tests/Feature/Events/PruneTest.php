<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Events\Sender\Endpoints;
use Padosoft\OpenApi\Events\Sender\Scope;

final class PruneTest extends EventsTestCase
{
    private const DAY = 86400;

    private function ago(float $days): int
    {
        return Carbon::now()->getTimestamp() - (int) ($days * self::DAY);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['fresh' => 1, 'retrying' => 3.5, 'month' => 29, 'old' => 31] as $name => $days) {
            DB::table('openapi_inbox')->insert(['event_key' => hash('sha256', $name), 'profile' => 'default', 'source' => 's', 'event_id' => $name, 'received_at' => $this->ago($days)]);
        }

        $endpoint = DB::table('openapi_webhook_endpoints')->insertGetId(['scope' => Scope::global()->key, 'url' => 'https://x.test/', 'event_types' => '["*"]', 'created_at' => $this->ago(400)]);

        foreach ([['delivered', 31], ['failed', 31], ['delivered', 29], ['pending', null]] as [$status, $days]) {
            $id = DB::table('openapi_webhook_deliveries')->insertGetId([
                'endpoint_id' => $endpoint, 'event_source' => 's', 'event_id' => $status.$days, 'type' => 't', 'payload' => '{}',
                'status' => $status, 'next_attempt_at' => $this->ago(400), 'created_at' => $this->ago(400),
                'finished_at' => $days === null ? null : $this->ago($days),
            ]);
            DB::table('openapi_webhook_attempts')->insert(['delivery_id' => $id, 'number' => 1, 'attempted_at' => $this->ago(400), 'outcome' => 'delivered', 'duration_ms' => 1]);
        }
    }

    /** @return list<mixed> */
    private function inbox(): array
    {
        return array_values(DB::table('openapi_inbox')->orderBy('received_at')->pluck('event_id')->all());
    }

    public function test_by_default_it_keeps_thirty_days_and_everything_unfinished(): void
    {
        self::assertSame(0, Artisan::call('openapi-events:prune'));

        self::assertSame(['month', 'retrying', 'fresh'], $this->inbox());
        self::assertSame(['delivered29', 'pending'], DB::table('openapi_webhook_deliveries')->orderBy('id')->pluck('event_id')->all());
        self::assertSame(2, DB::table('openapi_webhook_attempts')->count());
        self::assertSame(1, DB::table('openapi_webhook_endpoints')->count());
    }

    public function test_a_delivery_put_back_in_the_queue_meanwhile_is_kept_with_its_attempts(): void
    {
        $endpoint = DB::table('openapi_webhook_endpoints')->value('id');
        self::assertIsInt($endpoint);
        $retried = 0;
        DB::listen(static function (QueryExecuted $query) use ($endpoint, &$retried): void {
            if ($retried === 0 && str_starts_with($query->sql, 'select "id" from "openapi_webhook_deliveries"')) {
                $retried = app(Endpoints::class)->retry(Scope::global(), $endpoint);
            }
        });

        self::assertSame(0, Artisan::call('openapi-events:prune'));

        self::assertSame(1, $retried);
        self::assertSame(['failed31', 'delivered29', 'pending'], DB::table('openapi_webhook_deliveries')->orderBy('id')->pluck('event_id')->all());
        self::assertSame(3, DB::table('openapi_webhook_attempts')->count());
    }

    public function test_inbox_ids_a_sender_may_still_retry_are_never_removed(): void
    {
        self::assertSame(1, Artisan::call('openapi-events:prune', ['--inbox-days' => '3']));
        self::assertCount(4, $this->inbox());
        self::assertSame(4, DB::table('openapi_webhook_deliveries')->count(), 'nothing at all is removed');

        // Four days: the three of retrying and one of margin.
        self::assertSame(0, Artisan::call('openapi-events:prune', ['--inbox-days' => '4']));
        self::assertSame(['retrying', 'fresh'], $this->inbox());
    }

    public function test_the_floor_follows_the_configured_retry_window(): void
    {
        config()->set('openapi-events.receiver.sender_retry_window', 40 * self::DAY);

        self::assertSame(1, Artisan::call('openapi-events:prune', ['--inbox-days' => '30']));
        self::assertSame(0, Artisan::call('openapi-events:prune'), 'the default rises with the floor');
        self::assertCount(4, $this->inbox());
    }

    public function test_bad_numbers_are_refused(): void
    {
        foreach ([['--inbox-days' => 'x'], ['--delivery-days' => '0'], ['--delivery-days' => '-1']] as $options) {
            self::assertSame(1, Artisan::call('openapi-events:prune', $options));
        }

        self::assertCount(4, $this->inbox());
    }
}
