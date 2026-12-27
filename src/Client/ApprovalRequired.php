<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use RuntimeException;
use stdClass;

/** A person must approve the action first. Nothing was done yet. */
final class ApprovalRequired extends RuntimeException
{
    public function __construct(
        public readonly string $endpointId,
        public readonly stdClass $proposal,
        public readonly ?string $location = null,
    ) {
        parent::__construct("Request \"$endpointId\" waits for a person's approval.");
    }
}
