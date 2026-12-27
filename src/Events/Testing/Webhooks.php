<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Testing;

use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\Signature\Base64Url;
use Padosoft\OpenApi\Events\Signature\EventSigner;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Signature\KeySet;
use Padosoft\OpenApi\Events\Signature\SignedRequest;

/** Test helpers: a throw-away key and signed requests. */
final class Webhooks
{
    /** @return array{signer: HttpSigner, jwks: string, privateKey: string} a new Ed25519 key */
    public static function key(string $keyId = 'test'): array
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $signer = HttpSigner::ed25519($keyId, $seed);

        return [
            'signer' => $signer,
            'jwks' => (new KeySet($signer->verificationKey()))->toPublicJwkSet(),
            'privateKey' => Base64Url::encode($seed),
        ];
    }

    /**
     * A signed delivery of one event, or of a batch.
     *
     * @param  CloudEvent|list<CloudEvent>  $events
     */
    public static function request(EventSigner $signer, string $url, CloudEvent|array $events): SignedRequest
    {
        return $events instanceof CloudEvent
            ? self::raw($signer, $url, $events->toJson(), CloudEvent::MEDIA_TYPE)
            : self::raw($signer, $url, CloudEvent::toBatchJson($events), CloudEvent::BATCH_MEDIA_TYPE);
    }

    public static function raw(EventSigner $signer, string $url, string $body, string $contentType = CloudEvent::MEDIA_TYPE): SignedRequest
    {
        return new SignedRequest('POST', $url, $signer->sign('POST', $url, $contentType, $body), $body);
    }

    /**
     * The $server argument of Laravel's call() test method.
     *
     * @return array<string, string>
     */
    public static function server(SignedRequest $request): array
    {
        $server = [];

        foreach (array_keys($request->headers) as $name) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : "HTTP_$key"] = (string) $request->header($name);
        }

        return $server;
    }
}
