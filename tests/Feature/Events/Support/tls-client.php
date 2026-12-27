<?php

declare(strict_types=1);

// One request of the real transport, for TlsTest: php tls-client.php <host> <port>.

use Padosoft\OpenApi\Events\Security\Target;
use Padosoft\OpenApi\Events\Transport\CurlTransport;
use Padosoft\OpenApi\Events\Transport\TransportFailure;

require __DIR__.'/../../../../vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];

if (! is_array($arguments) || ! is_string($arguments[1] ?? null) || ! is_numeric($arguments[2] ?? null)) {
    exit(2);
}

[, $host, $port] = $arguments;
$target = new Target("https://$host:$port/", 'https', $host, (int) $port, ['127.0.0.1']);

try {
    echo (new CurlTransport(5000, 3000))->send('GET', $target, [], '', 100)->status;
} catch (TransportFailure $failure) {
    echo $failure->getMessage();
}
