<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Console;

use Illuminate\Console\Command;
use Throwable;

/** Exit code 0: fine. 1: errors found. 2: the check could not run. */
final class CheckCommand extends Command
{
    protected $signature = 'openapi:check {--json : Print JSON}';

    protected $description = 'Check that the API routes can be served';

    public function handle(ApiChecker $checker): int
    {
        try {
            $findings = $checker->check();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return 2;
        }

        $errors = count(array_filter($findings, fn (Finding $finding): bool => $finding->severity === 'error'));

        if ($this->option('json')) {
            $this->line((string) json_encode($findings, JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($findings as $finding) {
                $this->line("{$finding->severity} {$finding->code} [{$finding->endpoint}] {$finding->message} {$finding->fix}");
            }

            $this->line($errors === 0 ? 'The API can be served.' : "$errors errors.");
        }

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
