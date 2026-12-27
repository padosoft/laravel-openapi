<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events\Support;

use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Events\Security\Target;
use Padosoft\OpenApi\Events\Transport\TransportResult;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;

/** @internal records each send in the shared database, slowly enough for processes to overlap */
final class DatabaseTransport implements WebhookTransport
{
    public function send(string $method, Target $target, array $headers, string $body, int $maxResponseBytes): TransportResult
    {
        // Stands for a delivery that takes the whole process down.
        if (RecordingHandler::$die) {
            exit(3);
        }

        $event = json_decode($body);

        DB::table('test_effects')->insert([
            'event_id' => $event instanceof \stdClass && is_string($event->id) ? $event->id : '',
            'pid' => getmypid(),
        ]);
        usleep(100_000);

        return new TransportResult(204);
    }
}
