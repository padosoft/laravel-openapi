<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use Illuminate\Http\Request;
use LogicException;
use Padosoft\OpenApi\Concurrency\IfMatch;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Pagination\PageRequest;
use Padosoft\OpenApi\Policy\Subject;

/** Facts about the request that is being handled. */
final readonly class RequestContext
{
    /** @param mixed $body The decoded request body, for merge patches. Null when there is none. */
    public function __construct(
        public Request $request,
        public Endpoint $endpoint,
        public Actor $actor,
        public Tenant $tenant,
        public string $requestId,
        public mixed $body = null,
        public ?Subject $subject = null,
        public ?IfMatch $ifMatch = null,
        public ?string $idempotencyKey = null,
        public ?PageRequest $page = null,
    ) {}

    public function subject(): Subject
    {
        return $this->subject ?? throw new LogicException("Endpoint {$this->endpoint->id} has no subject.");
    }

    public function page(): PageRequest
    {
        return $this->page ?? throw new LogicException("Endpoint {$this->endpoint->id} is not paged.");
    }
}
