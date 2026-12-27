<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Response;

/**
 * Serves our current public key and the further ones listed for a rotation.
 *
 * A controller and not a closure: a cached route must not carry the application with it.
 */
final readonly class PublicKeysController
{
    public function __construct(private Container $container, private Repository $config) {}

    public function __invoke(): Response
    {
        $keys = [];
        $signer = $this->container->make(EventSigner::class);

        if ($signer instanceof HttpSigner) {
            $keys[] = $signer->verificationKey();
        }

        $set = json_decode((new KeySet(...$keys))->toPublicJwkSet(), true);
        $more = $this->config->get('openapi-events.signing.published_keys');

        if (is_string($more) && $more !== '') {
            $extra = json_decode(KeySet::fromJwkSet($more)->toPublicJwkSet(), true);
            $set = ['keys' => array_merge(
                is_array($set) && is_array($set['keys']) ? $set['keys'] : [],
                is_array($extra) && is_array($extra['keys']) ? $extra['keys'] : [],
            )];
        }

        return new Response(json_encode($set, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/jwk-set+json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
