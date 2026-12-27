<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Console;

use Illuminate\Console\Command;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Routing\HandlerLocator;

final class RoutesCommand extends Command
{
    protected $signature = 'openapi:routes {--json : Print JSON}';

    protected $description = 'List the endpoints of the API routes';

    public function handle(ApiInspector $inspector, HandlerLocator $handlers): int
    {
        $rows = [];

        foreach ($inspector->routes() as ['endpoint' => $endpoint, 'uri' => $uri]) {
            $rows[] = [
                'method' => $endpoint->method,
                'path' => $uri,
                'id' => $endpoint->id,
                'handler' => $handlers->exists($endpoint->handler) ? 'found' : 'missing',
                'scopes' => implode(' ', $endpoint->scopes),
                'actors' => $endpoint->actors === null ? 'all' : implode(' ', array_map(fn (ActorKind $kind): string => $kind->value, $endpoint->actors)),
                'agent' => $endpoint->agent->expose ? $endpoint->effect()->value : 'closed',
                'idempotency' => $endpoint->idempotency->value,
            ];
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_UNESCAPED_SLASHES));
        } elseif ($rows === []) {
            $this->line('No API routes.');
        } else {
            $this->table(array_keys($rows[0]), $rows);
        }

        return self::SUCCESS;
    }
}
