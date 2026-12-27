<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

/** A field that was not sent, as opposed to one sent as null. */
enum Missing
{
    case Value;
}
