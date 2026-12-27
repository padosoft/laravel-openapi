<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use stdClass;

/** Everything needed to show the action to a person and to run it later exactly as shown. */
final readonly class ProposalRequest
{
    /**
     * @param  string  $description  The `describe` sentence filled from the validated input.
     * @param  stdClass  $input  Validated wire input with `params`, `query`, `headers` and `body`.
     */
    public function __construct(
        public Actor $actor,
        public Tenant $tenant,
        public Action $action,
        public PolicyDecision $decision,
        public string $description,
        public stdClass $input,
        public ?string $ifMatch,
        public ?string $idempotencyKey,
        public string $requestId,
    ) {}
}
