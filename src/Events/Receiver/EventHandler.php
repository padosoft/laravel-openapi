<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

use Padosoft\OpenApi\Events\CloudEvent;

interface EventHandler
{
    /**
     * Does the work of one event, inside the transaction that records its id. Throwing rolls
     * both back and the sender tries again. Effects outside this database (mail, HTTP) must be
     * queued to run after the commit.
     *
     * Events may arrive out of order: judge by $event->time and $event->subject.
     */
    public function handle(CloudEvent $event): void;
}
