<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events\Support;

use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\Receiver\EventHandler;
use RuntimeException;

/** @internal writes one row per handled event, and can be told to be slow, to fail or to die */
final class RecordingHandler implements EventHandler
{
    public static ?CloudEvent $last = null;

    public static bool $fail = false;

    public static bool $die = false;

    public static int $sleepMs = 0;

    public function handle(CloudEvent $event): void
    {
        self::$last = $event;
        DB::table('test_effects')->insert(['event_id' => $event->id, 'pid' => getmypid()]);
        usleep(self::$sleepMs * 1000);

        if (self::$die) {
            exit(3); // A crash between the work and the commit.
        }

        if (self::$fail) {
            throw new RuntimeException('handler failed');
        }
    }
}
