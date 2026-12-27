<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

/** A registered endpoint, without its secret. */
final readonly class Endpoint
{
    /** @param list<string> $eventTypes */
    public function __construct(
        public int $id,
        public string $url,
        public array $eventTypes,
        public bool $active,
        public ?string $disabledReason,
    ) {}
}
