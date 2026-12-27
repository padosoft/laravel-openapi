<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

/** The operation ended in failure. `is()` and `$problem` work as on any error. */
final class OperationFailed extends ApiError
{
    public function __construct(string $endpointId, public readonly OperationState $operation)
    {
        $problem = $operation->error ?? (object) [
            'code' => 'unknown',
            'title' => 'Operation failed',
            'status' => 500,
            'detail' => "Operation \"{$operation->id}\" failed without saying why.",
        ];

        parent::__construct($endpointId, is_int($problem->status ?? null) ? $problem->status : 500, $problem);
    }
}
