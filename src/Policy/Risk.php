<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

enum Risk: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
