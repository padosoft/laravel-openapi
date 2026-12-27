<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Operations;

enum OperationStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Waiting = 'waiting';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
