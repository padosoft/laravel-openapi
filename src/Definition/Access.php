<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** Who may call an endpoint. */
enum Access: string
{
    /** The caller must be signed in. */
    case SignedIn = 'signed_in';

    /** Nobody needs to be. */
    case Public = 'public';
}
