<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Removes old inbox ids and finished deliveries with their attempts. Waiting deliveries and
 * endpoints are never removed.
 *
 * An inbox id that is removed while its sender still retries would let the event take effect
 * twice, so the command refuses to go below the longest retry time, plus a day.
 */
final class PruneCommand extends Command
{
    private const DAY = 86400;

    private const CHUNK = 1000;

    /** Our own senders retry for three days; a shorter setting does not lower the floor. */
    private const MIN_RETRY_WINDOW = 259_200;

    protected $signature = 'openapi-events:prune
        {--inbox-days= : Days to keep the ids of received events}
        {--delivery-days= : Days to keep finished deliveries and their attempts}';

    protected $description = 'Remove old webhook inbox ids, deliveries and attempts.';

    public function handle(ConnectionResolverInterface $database, Repository $config): int
    {
        $number = static function (string $key, int $default) use ($config): int {
            $value = $config->get("openapi-events.$key");

            return is_numeric($value) ? (int) $value : $default;
        };

        $window = max(
            self::MIN_RETRY_WINDOW,
            $number('receiver.sender_retry_window', self::MIN_RETRY_WINDOW),
            $number('sender.max_age', self::MIN_RETRY_WINDOW),
        );
        $floor = (int) ceil($window / self::DAY) + 1;

        $inbox = $this->days('inbox-days', max($floor, $number('prune.inbox_days', 30)));
        $deliveries = $this->days('delivery-days', $number('prune.delivery_days', 30));

        if ($inbox === null || $deliveries === null) {
            $this->error('Days must be a positive whole number.');

            return self::FAILURE;
        }

        if ($inbox < $floor) {
            $this->error("Keep inbox ids for at least $floor days: a sender may still retry before that.");

            return self::FAILURE;
        }

        $name = $config->get('openapi-events.database.connection');
        $connection = $database->connection(is_string($name) ? $name : null);
        $now = Carbon::now()->getTimestamp();

        $this->info('Inbox ids removed: '.$this->inbox($connection, $now - $inbox * self::DAY));
        $this->info('Deliveries removed: '.$this->deliveries($connection, $now - $deliveries * self::DAY));

        return self::SUCCESS;
    }

    private function days(string $option, int $default): ?int
    {
        $value = $this->option($option);

        if ($value === null) {
            return $default > 0 ? $default : null;
        }

        return is_string($value) && preg_match('/^[1-9]\d{0,4}$/D', $value) === 1 ? (int) $value : null;
    }

    private function inbox(ConnectionInterface $connection, int $before): int
    {
        $removed = 0;

        do {
            $keys = $connection->table('openapi_inbox')->where('received_at', '<', $before)->limit(self::CHUNK)->pluck('event_key')->all();
            $removed += $keys === [] ? 0 : $connection->table('openapi_inbox')->whereIn('event_key', $keys)->delete();
        } while (count($keys) === self::CHUNK);

        return $removed;
    }

    private function deliveries(ConnectionInterface $connection, int $before): int
    {
        $removed = 0;
        $finished = static fn (): Builder => $connection->table('openapi_webhook_deliveries')
            ->whereIn('status', ['delivered', 'failed'])->where('finished_at', '<', $before);

        do {
            $found = 0;

            $connection->transaction(function () use ($connection, $finished, &$found, &$removed): void {
                // Locked, so that retry() waits. The conditions are repeated below all the same,
                // for a database that does not lock rows.
                $ids = $finished()->limit(self::CHUNK)->lockForUpdate()->pluck('id')->all();
                $found = count($ids);

                if ($ids !== []) {
                    // Attempts first: the application may not enforce foreign keys.
                    $connection->table('openapi_webhook_attempts')
                        ->whereIn('delivery_id', $finished()->whereIn('id', $ids)->select('id'))->delete();
                    $removed += $finished()->whereIn('id', $ids)->delete();
                }
            }, 5);
        } while ($found === self::CHUNK);

        return $removed;
    }
}
