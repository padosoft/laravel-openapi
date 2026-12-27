<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Transport;

final readonly class TransportResult
{
    /**
     * @param  array<string, string>  $headers  names in lower case
     * @param  bool  $truncated  true when the answer was longer than the limit
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
        public bool $truncated = false,
    ) {}
}
