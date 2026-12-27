<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

/**
 * The typed answer of one call.
 *
 * @template-covariant T
 */
final readonly class Result
{
    /**
     * @param  T  $data
     * @param  array<string, string>  $headers  By lower-case name.
     */
    public function __construct(
        public mixed $data,
        public int $status,
        private array $headers = [],
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** The version to give as `$ifMatch` when changing what was read. */
    public function etag(): ?string
    {
        return $this->header('etag');
    }
}
