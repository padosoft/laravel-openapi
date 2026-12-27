<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

interface EventSigner
{
    /**
     * Signs one delivery attempt. Call it again for every attempt: a signature is short-lived.
     *
     * @return array<string, string> the Content-Type, Content-Digest, Signature-Input and Signature headers
     */
    public function sign(string $method, string $targetUri, string $contentType, string $body): array;
}
