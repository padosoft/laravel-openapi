<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\InvalidEvent;

interface Outbox
{
    /**
     * Saves events for delivery. Call it inside the transaction that makes the change they
     * describe: no change without its event, no event without its change. Only the endpoints
     * of the same scope get them.
     *
     * @param  iterable<CloudEvent>  $events
     *
     * @throws InvalidEvent when the data of one of them does not match the schema registered for its
     *                      type; none of them is saved then
     */
    public function append(Scope $scope, iterable $events): void;
}
