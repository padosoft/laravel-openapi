<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use RuntimeException;
use Throwable;

/** No usable answer arrived: offline, out of time, or not from this API. */
final class ConnectionError extends RuntimeException
{
    public const NETWORK = 'network';

    public const TIMEOUT = 'timeout';

    public const UNEXPECTED_ANSWER = 'unexpectedAnswer';

    /** @param  'network'|'timeout'|'unexpectedAnswer'  $reason */
    public function __construct(
        public readonly string $endpointId,
        public readonly string $reason,
        string $why = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(trim("Request \"$endpointId\" failed: $reason. $why"), 0, $previous);
    }
}
