<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events\Support;

// A second process for the concurrency tests: php worker.php relay|receive <json file>.

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Orchestra\Testbench\Foundation\Application;
use Padosoft\OpenApi\Events\EventsServiceProvider;
use Padosoft\OpenApi\Events\Receiver\ReceiveWebhook;
use Padosoft\OpenApi\Events\Security\Resolver;
use Padosoft\OpenApi\Events\Sender\Relay;
use Padosoft\OpenApi\Events\Testing\FakeResolver;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;
use Throwable;

require __DIR__.'/../../../../vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
$job = is_array($arguments) && is_string($arguments[2] ?? null) ? json_decode((string) file_get_contents($arguments[2]), true) : null;

if (! is_array($arguments) || ! is_array($job)) {
    exit(2);
}

// Booting writes a provider manifest. Each process gets its own: on Windows, two processes
// renaming onto the shared one fail with "access denied". The paths are relative to the
// Testbench skeleton.
$manifests = [];

foreach (['APP_SERVICES_CACHE' => 'services', 'APP_PACKAGES_CACHE' => 'packages'] as $variable => $name) {
    $_SERVER[$variable] = $_ENV[$variable] = $manifests[] = "bootstrap/cache/openapi-worker-$name-".getmypid().'.php';
}

$app = Application::create();

register_shutdown_function(static function () use ($app, $manifests): void {
    foreach ($manifests as $manifest) {
        if (is_file($app->basePath($manifest))) {
            unlink($app->basePath($manifest));
        }
    }
});
$config = $app->make(Repository::class);
$config->set('app.key', $job['appKey']);
$config->set('cache.default', 'array');
$config->set('logging.default', 'null');
Database::configure($config, true);
$app->register(EventsServiceProvider::class);

foreach (array_merge((array) $job['config'], (array) ($job['extra'] ?? [])) as $key => $value) {
    $config->set((string) $key, $value);
}

$app->instance(Resolver::class, new FakeResolver(['hooks.example.test' => ['93.184.216.34']]));
$app->instance(WebhookTransport::class, new DatabaseTransport);
RecordingHandler::$sleepMs = 300;
RecordingHandler::$die = ($job['die'] ?? false) === true;

// Start together with the other processes: each says it is ready and waits for the rest.
// A fixed delay is not enough, because booting can take longer on a busy machine.
touch($arguments[2].'.ready.'.getmypid());
$deadline = microtime(true) + 60;

while (count(glob($arguments[2].'.ready.*') ?: []) < $job['workers']) {
    if (microtime(true) > $deadline) {
        exit(4);
    }

    usleep(1000);
}

if ($arguments[1] === 'relay') {
    echo $app->make(Relay::class)->run(1000, 1000);
    exit(0);
}

if (! is_string($job['url']) || ! is_string($job['body'])) {
    exit(2);
}

$request = Request::create($job['url'], 'POST', [], [], [], (array) $job['server'], $job['body']);

try {
    echo $app->make(ReceiveWebhook::class)->handle($request, static fn (): never => exit(2))->getStatusCode();
} catch (Throwable $error) {
    $app->make(ExceptionHandler::class)->report($error);
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    echo 500;
}
