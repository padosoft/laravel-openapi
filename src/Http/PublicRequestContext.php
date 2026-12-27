<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use Illuminate\Http\Request;
use LogicException;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Pagination\PageRequest;

/**
 * Facts about a request to a public endpoint. There may be no caller and there is never a tenant,
 * so a handler cannot rely on either by mistake.
 */
final readonly class PublicRequestContext
{
    /**
     * @param  ?Actor  $actor  Set when the caller sent credentials that were recognised.
     * @param  mixed  $body  The decoded request body. Null when there is none.
     */
    public function __construct(
        public Request $request,
        public Endpoint $endpoint,
        public ?Actor $actor,
        public string $requestId,
        public mixed $body = null,
        public ?PageRequest $page = null,
    ) {}

    public function page(): PageRequest
    {
        return $this->page ?? throw new LogicException("Endpoint {$this->endpoint->id} is not paged.");
    }
}
