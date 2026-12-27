<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

/** Why a signature was refused. For the log only: every case gets the same answer on the wire. */
enum Rejection: string
{
    case TooLarge = 'body_too_large';
    case Missing = 'signature_missing';
    case Malformed = 'signature_malformed';
    case Components = 'components_not_covered';
    case Tag = 'wrong_tag';
    case UnknownKey = 'unknown_key';
    case Algorithm = 'algorithm_mismatch';
    case Stale = 'created_outside_window';
    case Digest = 'digest_mismatch';
    case Signature = 'bad_signature';
}
