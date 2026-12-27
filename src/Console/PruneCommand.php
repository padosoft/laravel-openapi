<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Console;

use Illuminate\Console\Command;
use Padosoft\OpenApi\Idempotency\DatabaseIdempotencyStore;

final class PruneCommand extends Command
{
    protected $signature = 'openapi:prune';

    protected $description = 'Delete expired idempotency records';

    public function handle(DatabaseIdempotencyStore $store): int
    {
        $this->line('Deleted '.$store->prune().' expired records.');

        return self::SUCCESS;
    }
}
