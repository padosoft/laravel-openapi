<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

/**
 * Proves who sent a request. Implement it to read another signature scheme.
 */
interface EventVerifier
{
    /** @throws SignatureRejected */
    public function verify(SignedRequest $request): VerifiedSignature;
}
