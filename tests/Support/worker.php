<?php

declare(strict_types=1);

use Padosoft\OpenApi\Definition\EndpointDefinition;
use Padosoft\OpenApi\Tests\Support\WorkerCase;

// The result goes to standard output, so notices of the dependencies must not be written there.
error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__.'/../../vendor/autoload.php';

/** @var array{call: array{endpoint: class-string<EndpointDefinition>}, holdAt: ?string, folder: string} $job */
$job = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

echo (new WorkerCase('send'))->send($job);
