<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

use Padosoft\OpenApi\Definition\Effect;
use Padosoft\OpenApi\Identity\Tenant;

final readonly class Action
{
    /** @param string $name The endpoint id, for example `books.create`. */
    public function __construct(
        public string $name,
        public Effect $effect,
        public Tenant $tenant,
        public ?Subject $subject = null,
        public Risk $risk = Risk::Low,
    ) {}
}
