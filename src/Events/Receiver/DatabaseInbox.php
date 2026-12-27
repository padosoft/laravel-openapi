<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use LogicException;

/** An inbox in the application's database. A unique key decides between concurrent deliveries. */
final readonly class DatabaseInbox implements Inbox
{
    public function __construct(private ConnectionResolverInterface $database, private ?string $connection = null) {}

    public function claim(string $profile, string $source, string $id): Claim
    {
        $connection = $this->database->connection($this->connection);

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Inbox::claim() needs an open transaction.');
        }

        $inserted = $connection->table('openapi_inbox')->insertOrIgnore([
            // A digest, so that long ids are never cut short into false duplicates.
            'event_key' => hash('sha256', json_encode([$profile, $source, $id], JSON_THROW_ON_ERROR)),
            'profile' => $profile,
            'source' => $source,
            'event_id' => $id,
            'received_at' => Carbon::now()->getTimestamp(),
        ]);

        return $inserted === 1 ? Claim::New : Claim::Duplicate;
    }
}
