<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use Closure;

/** The event being handled right now, so that events it causes can point back to it. */
final class EventContext
{
    private ?CloudEvent $current = null;

    public function current(): ?CloudEvent
    {
        return $this->current;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function handling(CloudEvent $event, Closure $work): mixed
    {
        $previous = $this->current;
        $this->current = $event;

        try {
            return $work();
        } finally {
            $this->current = $previous;
        }
    }
}
