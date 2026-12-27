<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Support;

use Illuminate\Contracts\Config\Repository;
use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Tests\TestCase;
use RuntimeException;

/** The test application in a second process. It uses the tables the parent made. */
final class WorkerCase extends TestCase
{
    /** @param array{call: array{endpoint: class-string<EndpointDefinition>, params?: array<string, string>, body?: array<string, mixed>, key?: string, ifMatch?: string}, holdAt: ?string, folder: string} $job */
    public function send(array $job): string
    {
        $this->setUp();
        $folder = $job['folder'];
        $this->probe()->hook = function (string $point) use ($job, $folder): void {
            if ($point !== $job['holdAt']) {
                return;
            }

            touch($folder.'/inside');
            $limit = microtime(true) + 40;

            while (! is_file($folder.'/release')) {
                if (microtime(true) > $limit) {
                    throw new RuntimeException('Never released.');
                }

                usleep(20_000);
                clearstatcache();
            }
        };

        $call = $job['call'];
        $response = $this->api()->call(
            $call['endpoint'],
            $call['params'] ?? [],
            body: $call['body'] ?? null,
            ifMatch: $call['ifMatch'] ?? null,
            idempotencyKey: $call['key'] ?? null,
        );

        return (string) json_encode([
            'status' => $response->getStatusCode(),
            'replayed' => $response->headers->has('Idempotency-Replayed'),
            'body' => $response->json(),
        ]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->make(Repository::class)->set('database.connections.testing', self::postgres());
    }

    protected function defineDatabaseMigrations(): void {}
}
