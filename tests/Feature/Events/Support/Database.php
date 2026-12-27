<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/** @internal test support */
final class Database
{
    public static function configure(Repository $config, bool $postgres): void
    {
        $config->set('database.default', 'events');

        if (! $postgres) {
            $config->set('database.connections.events', ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);

            return;
        }

        $url = parse_url((string) getenv('OPENAPI_TEST_PGSQL_URL'));

        if (! isset($url['host'], $url['port'], $url['user'], $url['pass'], $url['path'])) {
            throw new InvalidArgumentException('OPENAPI_TEST_PGSQL_URL must be pgsql://user:password@host:port/database');
        }

        $config->set('database.connections.events', [
            'driver' => 'pgsql', 'host' => $url['host'], 'port' => $url['port'], 'database' => ltrim($url['path'], '/'),
            'username' => $url['user'], 'password' => $url['pass'], 'charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'disable',
        ]);
    }
}
