<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use RuntimeException;

/** Somebody cancelled the operation. */
final class OperationCancelled extends RuntimeException
{
    public function __construct(
        public readonly string $endpointId,
        public readonly OperationState $operation,
    ) {
        parent::__construct("Operation \"{$operation->id}\" was cancelled.");
    }
}
