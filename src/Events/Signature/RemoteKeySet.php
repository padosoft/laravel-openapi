<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\UnresolvableTarget;
use Padosoft\OpenApi\Events\Security\UnsafeTarget;
use Padosoft\OpenApi\Events\Transport\TransportFailure;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;

/**
 * A sender's published JWK Set, so that it can change keys without contacting us.
 *
 * A fetched set is fresh for an hour. While it is fetched again, or while its host cannot be
 * reached, the keys already known stay valid, up to 24 hours after the last successful fetch.
 * A key the host has removed ends at the next successful fetch. An unknown key id fetches the
 * set again, at most once a minute, because anybody can send a made-up key id. A set with an
 * HMAC secret in it is refused whole: a published secret means something is badly wrong.
 */
final readonly class RemoteKeySet implements KeyResolver
{
    private const FRESH = 3600;

    private const KEPT = 86400;

    private const REFETCH_AFTER = 60;

    private const MAX_BYTES = 65536;

    public function __construct(
        private string $url,
        private Cache $cache,
        private EndpointGuard $guard,
        private WebhookTransport $transport,
    ) {}

    public function find(string $keyId): ?VerificationKey
    {
        $name = 'openapi-events:jwks:'.hash('sha256', $this->url);
        $cached = $this->cache->get($name);
        $now = Carbon::now()->getTimestamp();
        $known = null;

        if (is_array($cached) && is_string($cached['set'] ?? null) && is_int($cached['at'] ?? null) && $now - $cached['at'] < self::KEPT) {
            $known = KeySet::fromJwkSet($cached['set'])->find($keyId);

            if ($known !== null && $now - $cached['at'] < self::FRESH) {
                return $known;
            }
        }

        // One request fetches; the others, meanwhile, go on with what is known.
        if (! $this->cache->add($name.':fetched', true, self::REFETCH_AFTER)) {
            return $known;
        }

        $fresh = $this->fetch();

        if ($fresh === null) {
            return $known;
        }

        $this->cache->put($name, ['set' => $fresh, 'at' => $now], self::KEPT);

        return KeySet::fromJwkSet($fresh)->find($keyId);
    }

    /** Null on any failure. */
    private function fetch(): ?string
    {
        try {
            $response = $this->transport->send(
                'GET', $this->guard->inspect($this->url), ['Accept' => 'application/jwk-set+json, application/json'], '', self::MAX_BYTES,
            );

            if ($response->status !== 200 || $response->truncated || $this->holdsSecret($response->body)) {
                return null;
            }

            KeySet::fromJwkSet($response->body);

            return $response->body;
        } catch (UnsafeTarget|UnresolvableTarget|TransportFailure|InvalidArgumentException) {
            return null;
        }
    }

    private function holdsSecret(string $json): bool
    {
        $set = json_decode($json, true, 16);

        return is_array($set) && is_array($set['keys'] ?? null) && array_filter(
            $set['keys'],
            static fn (mixed $key): bool => is_array($key) && ($key['kty'] ?? null) === 'oct',
        ) !== [];
    }
}
