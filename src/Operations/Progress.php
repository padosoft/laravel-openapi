<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Operations;

final readonly class Progress
{
    /** @param int|float|null $percent Null when not known. Never invent it. */
    public function __construct(public ?string $stage = null, public int|float|null $percent = null, public ?string $message = null) {}
}
