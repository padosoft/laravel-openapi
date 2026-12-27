<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

interface Inbox
{
    /**
     * Records an event id. Call it inside the transaction that does the work, so that both
     * happen or neither does. Ids are remembered for each sender profile: one sender cannot
     * make another's event look like a duplicate.
     */
    public function claim(string $profile, string $source, string $id): Claim;
}
