<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

enum Effect: string
{
    case Read = 'read';
    case Write = 'write';
    /** The endpoint only creates something that a person must confirm. */
    case Propose = 'propose';
}
