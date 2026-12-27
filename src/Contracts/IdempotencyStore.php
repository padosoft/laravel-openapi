<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Contracts;

use Closure;
use Padosoft\OpenApi\Idempotency\IdempotencyKey;
use Padosoft\OpenApi\Idempotency\IdempotencyResult;
use Padosoft\OpenApi\Idempotency\IdempotentOutcome;

interface IdempotencyStore
{
    /**
     * Runs `$work` once for a key. The record and the changes made by `$work` are saved together.
     *
     * A remembered answer is returned without running `$work`. When `$work` throws, nothing is saved
     * and the key stays free. Throws an `idempotency_in_progress` problem when another request holds
     * the key, and `idempotency_key_reused` when the fingerprint differs.
     *
     * @param  Closure(): IdempotentOutcome  $work
     */
    public function execute(IdempotencyKey $key, string $fingerprint, Closure $work): IdempotencyResult;
}
