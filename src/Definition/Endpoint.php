<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

use Padosoft\OpenApi\Data\Data;
use Padosoft\OpenApi\Identity\ActorKind;
use Padosoft\OpenApi\Problems\ApiProblem;

/** Everything the runtime reads about one endpoint. Schema values are file names in the API's schema folder. */
final readonly class Endpoint
{
    /**
     * @param  class-string<ApiDefinition>  $api
     * @param  string  $path  Path below the mount point, with `{name}` for parameters.
     * @param  class-string  $handler  Interface that the application implements and binds.
     * @param  class-string<Data>  $input
     * @param  list<string>  $scopes  The actor needs all of them.
     * @param  ?list<ActorKind>  $actors  Null allows every kind.
     * @param  list<string>  $contentTypes  Accepted request media types.
     * @param  array<int, ?string>  $responses  Status to schema file; null means no body.
     * @param  array<string, string>  $serverRules  Rule name to the handler method that checks it.
     * @param  list<class-string<ApiProblem>>  $errors
     * @param  ?int  $maxBodyBytes  Null uses the configured limit.
     */
    public function __construct(
        public string $api,
        public string $id,
        public string $method,
        public string $path,
        public string $handler,
        public string $input,
        public Agent $agent,
        public array $scopes = [],
        public ?array $actors = null,
        public ?string $paramsSchema = null,
        public ?string $querySchema = null,
        public ?string $headersSchema = null,
        public ?string $bodySchema = null,
        public bool $bodyRequired = false,
        public array $contentTypes = ['application/json'],
        public array $responses = [],
        public ?string $proposalSchema = null,
        public IdempotencyMode $idempotency = IdempotencyMode::None,
        public bool $ifMatch = false,
        public ?SubjectRef $subject = null,
        public ?CursorPagination $pagination = null,
        public ?Deprecation $deprecation = null,
        public array $serverRules = [],
        public array $errors = [],
        public ?int $maxBodyBytes = null,
        public Access $access = Access::SignedIn,
    ) {}

    /**
     * What a public endpoint declares that only makes sense with a signed in caller. An endpoint
     * with any of these is not served.
     *
     * @return list<string>
     */
    public function accessViolations(): array
    {
        if ($this->access !== Access::Public) {
            return [];
        }

        return array_keys(array_filter([
            'scopes' => $this->scopes !== [],
            'actors' => $this->actors !== null,
            'idempotency' => $this->idempotency !== IdempotencyMode::None,
            'agent writes' => $this->agent->expose && $this->effect() !== Effect::Read,
            'a subject' => $this->subject !== null,
            'If-Match' => $this->ifMatch,
        ]));
    }

    public function effect(): Effect
    {
        return $this->agent->effect ?? (in_array($this->method, ['GET', 'HEAD'], true) ? Effect::Read : Effect::Write);
    }
}
