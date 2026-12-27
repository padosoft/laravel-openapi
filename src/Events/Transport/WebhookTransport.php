<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Transport;

use Padosoft\OpenApi\Events\Security\Target;

interface WebhookTransport
{
    /**
     * Sends one request to the checked addresses of the target, without following redirects.
     *
     * @param  array<string, string>  $headers
     *
     * @throws TransportFailure
     */
    public function send(string $method, Target $target, array $headers, string $body, int $maxResponseBytes): TransportResult;
}
