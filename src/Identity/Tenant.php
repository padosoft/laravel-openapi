<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Identity;

final readonly class Tenant
{
    public function __construct(public string $id) {}
}
