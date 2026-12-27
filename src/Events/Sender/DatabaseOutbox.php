<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use LogicException;
use Padosoft\OpenApi\Events\EventSchemas;
use stdClass;

/** One delivery row per subscribed endpoint, written in the application's own transaction. */
final readonly class DatabaseOutbox implements Outbox
{
    /** @param int $branches `openapi.max_union_branches`, as the receiver applies it */
    public function __construct(
        private ConnectionResolverInterface $database,
        private EventSchemas $schemas,
        private ?string $connection = null,
        private int $branches = 1024,
    ) {}

    public function append(Scope $scope, iterable $events): void
    {
        $connection = $this->database->connection($this->connection);

        if (! $connection instanceof Connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Outbox::append() needs the transaction of the change it describes.');
        }

        $checked = [];

        // All of them before anything is written. A wrong event would be refused by every
        // receiver, and be lost after the change was saved.
        foreach ($events as $event) {
            $payload = $event->toJson();
            // What is checked is what the receiver will read.
            $sent = json_decode($payload, false, 1024, JSON_THROW_ON_ERROR);
            $this->schemas->assertSendable($event->type, $sent instanceof stdClass ? ($sent->data ?? null) : null, $this->branches);
            $checked[] = [$event, $payload];
        }

        $endpoints = $this->endpoints($connection, $scope);
        $now = Carbon::now()->getTimestamp();

        foreach ($checked as [$event, $payload]) {
            $rows = [];

            foreach ($endpoints as $id => $types) {
                if (in_array('*', $types, true) || in_array($event->type, $types, true)) {
                    $rows[] = [
                        'endpoint_id' => $id,
                        'event_source' => $event->source,
                        'event_id' => $event->id,
                        'type' => $event->type,
                        'payload' => $payload,
                        'status' => 'pending',
                        'next_attempt_at' => $now,
                        'created_at' => $now,
                    ];
                }
            }

            if ($rows !== []) {
                $connection->table('openapi_webhook_deliveries')->insert($rows);
            }
        }
    }

    /** @return array<int, list<string>> */
    private function endpoints(ConnectionInterface $connection, Scope $scope): array
    {
        $endpoints = [];

        foreach ($connection->table('openapi_webhook_endpoints')->where('scope', $scope->key)->where('active', true)->get(['id', 'event_types']) as $row) {
            $row = (array) $row;
            $types = json_decode(Row::string($row, 'event_types'), true);
            $endpoints[Row::int($row, 'id')] = is_array($types) ? array_values(array_filter($types, is_string(...))) : [];
        }

        return $endpoints;
    }
}
