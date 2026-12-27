<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

/** A delivery will not be tried again. */
final readonly class DeliveryFailed
{
    public function __construct(
        public int $deliveryId,
        public int $endpointId,
        public string $eventId,
        public Outcome $outcome,
    ) {}
}
