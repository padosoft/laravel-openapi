<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

/** Tell the endpoint's owner. */
final readonly class EndpointDisabled
{
    public function __construct(public int $endpointId, public string $reason) {}
}
