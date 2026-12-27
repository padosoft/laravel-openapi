<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use InvalidArgumentException;
use SensitiveParameter;

/** A verification key: an Ed25519 public key or an HMAC secret. */
final readonly class VerificationKey
{
    private function __construct(
        public string $keyId,
        public Algorithm $algorithm,
        #[SensitiveParameter] private string $material,
    ) {
        if ($keyId === '') {
            throw new InvalidArgumentException('A key needs a key id.');
        }
    }

    /** @param string $publicKey the 32 raw bytes */
    public static function ed25519(string $keyId, string $publicKey): self
    {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('An Ed25519 public key has 32 bytes.');
        }

        return new self($keyId, Algorithm::Ed25519, $publicKey);
    }

    public static function hmac(string $keyId, #[SensitiveParameter] string $secret): self
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('An HMAC secret needs at least 32 bytes.');
        }

        return new self($keyId, Algorithm::HmacSha256, $secret);
    }

    public function verifies(string $message, string $signature): bool
    {
        if ($this->algorithm === Algorithm::HmacSha256) {
            return hash_equals(hash_hmac('sha256', $message, $this->material, true), $signature);
        }

        return strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && $this->material !== ''
            && sodium_crypto_sign_verify_detached($signature, $message, $this->material);
    }

    /**
     * The public JWK (RFC 8037). Secrets are never exported.
     *
     * @return array{kty: string, crv: string, x: string, kid: string, use: string, alg: string}|null
     */
    public function toPublicJwk(): ?array
    {
        if ($this->algorithm !== Algorithm::Ed25519) {
            return null;
        }

        return [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => Base64Url::encode($this->material),
            'kid' => $this->keyId,
            'use' => 'sig',
            'alg' => 'EdDSA',
        ];
    }
}
