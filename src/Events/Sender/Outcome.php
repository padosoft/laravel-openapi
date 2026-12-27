<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

/** What one attempt led to. Stored with the attempt. */
enum Outcome: string
{
    case Delivered = 'delivered';
    case Gone = 'gone';
    case Throttled = 'throttled';
    case Unauthorized = 'unauthorized';
    case Rejected = 'rejected';
    case ServerError = 'server_error';
    case NoAnswer = 'no_answer';
    case UnsafeTarget = 'unsafe_target';
    case InternalError = 'internal_error';
    /** A relay took the delivery and never reported: it probably died. */
    case Unfinished = 'unfinished';
    /** Given up because too many claims in a row never reported. */
    case Abandoned = 'abandoned';

    /** True for answers that mean the receiver is set up wrongly: only a few retries. */
    public function isClientError(): bool
    {
        return $this === self::Rejected || $this === self::UnsafeTarget;
    }
}
