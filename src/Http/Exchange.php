<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use LogicException;
use Padosoft\OpenApi\Concurrency\IfMatch;
use Padosoft\OpenApi\Data\Data;
use Padosoft\OpenApi\Definition\Access;
use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Pagination\PageRequest;
use Padosoft\OpenApi\Policy\Subject;
use stdClass;

/** The state of one request as it moves through the steps. A new one is made for every request. */
final class Exchange
{
    public ?Actor $actor = null;

    public ?Tenant $tenant = null;

    public ?ValidatedRequest $validated = null;

    public ?Data $input = null;

    public ?PageRequest $page = null;

    public ?string $idempotencyKey = null;

    public ?Subject $subject = null;

    public ?IfMatch $ifMatch = null;

    /** True from the moment the application's handler is called. */
    public bool $handlerStarted = false;

    public function __construct(
        public readonly Request $request,
        public readonly Endpoint $endpoint,
        public readonly Api $api,
        public readonly string $requestId,
    ) {}

    public function actor(): Actor
    {
        return $this->actor ?? throw new LogicException('The sign-in step has not run.');
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new LogicException('The tenant step has not run.');
    }

    public function input(): Data
    {
        return $this->input ?? throw new LogicException('The validation step has not run.');
    }

    public function wire(): stdClass
    {
        return $this->validated->wire ?? throw new LogicException('The validation step has not run.');
    }

    public function isPublic(): bool
    {
        return $this->endpoint->access === Access::Public;
    }

    /**
     * The route pattern that was reached, with every parameter it was reached with: those of the
     * mount point too, also when a middleware has taken them from the route.
     *
     * @return array{string, stdClass}
     */
    public function mount(): array
    {
        $route = $this->request->route();

        return $route instanceof Route ? [$route->uri(), (object) $route->originalParameters()] : ['', new stdClass];
    }

    public function context(): RequestContext|PublicRequestContext
    {
        if ($this->isPublic()) {
            return new PublicRequestContext($this->request, $this->endpoint, $this->actor, $this->requestId, $this->validated?->wire->body ?? null, $this->page);
        }

        return new RequestContext(
            $this->request,
            $this->endpoint,
            $this->actor(),
            $this->tenant(),
            $this->requestId,
            $this->validated?->wire->body ?? null,
            $this->subject,
            $this->ifMatch,
            $this->idempotencyKey,
            $this->page,
        );
    }
}
