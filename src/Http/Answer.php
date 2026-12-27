<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use Padosoft\OpenApi\Concurrency\EntityTag;
use Padosoft\OpenApi\Operations\Operation;

/** What goes back to the caller, before it is encoded. */
final readonly class Answer
{
    /**
     * @param  mixed  $body  Data, decoded JSON, an Operation, or null for no body.
     * @param  array<string, string>  $headers
     * @param  ?string  $encoded  A body that is already JSON text, used when an answer is replayed.
     */
    private function __construct(
        public int $status,
        public mixed $body = null,
        public array $headers = [],
        public int|string|null $revision = null,
        public ?string $encoded = null,
        public bool $proposal = false,
    ) {}

    public static function json(int $status, mixed $body): self
    {
        return new self($status, $body);
    }

    public static function noContent(): self
    {
        return new self(204);
    }

    public static function operation(Operation $operation): self
    {
        return new self(202, $operation, [
            'Location' => $operation->location,
            'Retry-After' => (string) $operation->retryAfter,
        ]);
    }

    /** @param array<string, string> $headers */
    public static function proposal(mixed $body, array $headers = []): self
    {
        return new self(202, $body, $headers, proposal: true);
    }

    /** @param array<string, string> $headers */
    public static function encoded(int $status, ?string $body, array $headers): self
    {
        return new self($status, headers: $headers, encoded: $body);
    }

    /** Sets the revision from which the `ETag` is made. */
    public function withRevision(int|string $revision): self
    {
        return new self($this->status, $this->body, $this->headers, $revision, $this->encoded, $this->proposal);
    }

    public function withLocation(string $location): self
    {
        return $this->withHeader('Location', $location);
    }

    public function withHeader(string $name, string $value): self
    {
        return new self($this->status, $this->body, [$name => $value] + $this->headers, $this->revision, $this->encoded, $this->proposal);
    }

    public function withBody(mixed $body): self
    {
        return new self($this->status, $body, $this->headers, $this->revision, $this->encoded, $this->proposal);
    }

    /** The `ETag` header for the revision, added to the headers. */
    public function withEntityTag(): self
    {
        return $this->revision === null ? $this : $this->withHeader('ETag', EntityTag::fromRevision($this->revision));
    }

    public function content(): ?string
    {
        if ($this->encoded !== null || $this->body === null) {
            return $this->encoded;
        }

        return json_encode($this->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
