<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Idempotency;

/** What the work under a key produced. */
final readonly class IdempotentOutcome
{
    /**
     * @param  bool  $keepChanges  False rolls back what the work wrote, and still remembers the answer.
     */
    public function __construct(public StoredAnswer $answer, public bool $keepChanges = true) {}
}
