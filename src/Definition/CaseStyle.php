<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

use Illuminate\Support\Str;

enum CaseStyle: string
{
    case Snake = 'snake_case';
    case Camel = 'camelCase';

    /** Converts a name written by this package in snake_case. */
    public function apply(string $snake): string
    {
        return $this === self::Camel ? Str::camel($snake) : $snake;
    }
}
