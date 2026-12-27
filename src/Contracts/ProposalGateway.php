<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Contracts;

use Padosoft\OpenApi\Policy\Proposal;
use Padosoft\OpenApi\Policy\ProposalRequest;

/** Records an action that waits for a person. The package stores nothing by itself. */
interface ProposalGateway
{
    public function propose(ProposalRequest $request): Proposal;
}
