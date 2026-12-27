<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

/**
 * An answer of success before it becomes typed data.
 *
 * @internal
 */
final readonly class RawAnswer
{
    /** @param  array<string, string>  $headers  By lower-case name. */
    public function __construct(
        public ClientEndpoint $endpoint,
        public int $status,
        public mixed $body,
        public array $headers,
        public string $url,
    ) {}

    /** The proposal, when the action waits for a person. */
    public function proposal(): ?\stdClass
    {
        return $this->endpoint->approval && $this->status === 202 && $this->body instanceof \stdClass
            && ($this->body->object ?? null) === 'proposal' ? $this->body : null;
    }
}
