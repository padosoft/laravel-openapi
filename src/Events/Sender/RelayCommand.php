<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use Illuminate\Console\Command;

final class RelayCommand extends Command
{
    protected $signature = 'openapi-events:relay
        {--limit=100 : Most attempts in this run}
        {--per-endpoint=10 : Most attempts for one endpoint in this run}';

    protected $description = 'Send the webhooks that are due. Safe to run in several processes.';

    public function handle(Relay $relay): int
    {
        $limit = $this->option('limit');
        $perEndpoint = $this->option('per-endpoint');

        foreach ([$limit, $perEndpoint] as $number) {
            if (! is_numeric($number) || (int) $number < 1) {
                $this->error('--limit and --per-endpoint must be positive numbers.');

                return self::FAILURE;
            }
        }

        $this->info('Attempts made: '.$relay->run((int) $limit, (int) $perEndpoint));

        return self::SUCCESS;
    }
}
