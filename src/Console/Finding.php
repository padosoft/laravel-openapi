<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Console;

final readonly class Finding
{
    public function __construct(
        public string $code,
        public string $severity,
        public string $endpoint,
        public string $message,
        public string $fix,
    ) {}
}
