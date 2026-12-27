<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

enum IdempotencyMode: string
{
    case None = 'none';
    case Optional = 'optional';
    case Required = 'required';
}
