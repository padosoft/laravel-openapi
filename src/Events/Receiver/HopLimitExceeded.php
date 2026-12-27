<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

use Padosoft\OpenApi\Events\CloudEvent;

/** Raise an alert on this: two systems are probably feeding each other. */
final readonly class HopLimitExceeded
{
    public function __construct(public CloudEvent $event) {}
}
