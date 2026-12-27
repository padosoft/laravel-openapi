<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Testing;

use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Policy\Proposal;
use Padosoft\OpenApi\Policy\ProposalRequest;

/** Keeps proposals in memory. Bind one instance to read what was asked. */
final class FakeProposalGateway implements ProposalGateway
{
    /** @var list<ProposalRequest> */
    public array $requests = [];

    public function propose(ProposalRequest $request): Proposal
    {
        $this->requests[] = $request;
        $id = 'prp_'.count($this->requests);

        return new Proposal($id, '/proposals/'.$id, ['status' => 'pending', 'description' => $request->description]);
    }
}
