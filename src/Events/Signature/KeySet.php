<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use InvalidArgumentException;
use JsonException;

/**
 * Keys by key id, read from a JWK Set (RFC 7517). Two or more keys may be valid at once,
 * which is how a key is rotated.
 */
final class KeySet implements KeyResolver
{
    /** @var array<string, VerificationKey> */
    private array $keys = [];

    public function __construct(VerificationKey ...$keys)
    {
        foreach ($keys as $key) {
            $this->keys[$key->keyId] = $key;
        }
    }

    /**
     * Keys of another type or curve are skipped, as RFC 7517 section 5 asks. "oct" keys are
     * HMAC secrets and are read only when $allowSecrets is true: never for a set fetched remotely.
     */
    public static function fromJwkSet(string $json, bool $allowSecrets = false): self
    {
        try {
            $set = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The JWK Set is not valid JSON.');
        }

        if (! is_array($set) || ! is_array($set['keys'] ?? null)) {
            throw new InvalidArgumentException('A JWK Set is an object with a "keys" list.');
        }

        $keys = [];

        foreach ($set['keys'] as $jwk) {
            if (! is_array($jwk) || ! is_string($jwk['kid'] ?? null) || $jwk['kid'] === '') {
                continue;
            }

            if (($jwk['kty'] ?? null) === 'OKP' && ($jwk['crv'] ?? null) === 'Ed25519' && is_string($jwk['x'] ?? null)) {
                $bytes = Base64Url::decode($jwk['x']);

                if ($bytes !== null && strlen($bytes) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                    $keys[] = VerificationKey::ed25519($jwk['kid'], $bytes);
                }
            } elseif ($allowSecrets && ($jwk['kty'] ?? null) === 'oct' && is_string($jwk['k'] ?? null)) {
                $secret = Base64Url::decode($jwk['k']);

                if ($secret !== null && strlen($secret) >= 32) {
                    $keys[] = VerificationKey::hmac($jwk['kid'], $secret);
                }
            }
        }

        return new self(...$keys);
    }

    public function find(string $keyId): ?VerificationKey
    {
        return $this->keys[$keyId] ?? null;
    }

    public function toPublicJwkSet(): string
    {
        $jwks = [];

        foreach ($this->keys as $key) {
            if (($jwk = $key->toPublicJwk()) !== null) {
                $jwks[] = $jwk;
            }
        }

        return json_encode(['keys' => $jwks], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
