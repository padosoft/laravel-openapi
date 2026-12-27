<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Padosoft\OpenApi\Events\StructuredFields\ByteSequence;
use Padosoft\OpenApi\Events\StructuredFields\InnerList;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\Serializer;
use SensitiveParameter;

/** Signs webhooks with RFC 9421 over an RFC 9530 digest. */
final readonly class HttpSigner implements EventSigner
{
    public const TAG = 'padosoft-webhook';

    public const COMPONENTS = ['@method', '@target-uri', 'content-type', 'content-digest'];

    private function __construct(
        public string $keyId,
        public Algorithm $algorithm,
        #[SensitiveParameter] private string $secret,
    ) {
        if (preg_match('/^[\x20-\x7e]+$/D', $keyId) !== 1) {
            throw new InvalidArgumentException('A key id is printable ASCII.');
        }
    }

    /** @param string $seed the 32 byte private key, the "d" member of the JWK */
    public static function ed25519(string $keyId, #[SensitiveParameter] string $seed): self
    {
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new InvalidArgumentException('An Ed25519 private key has 32 bytes.');
        }

        return new self($keyId, Algorithm::Ed25519, sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed)));
    }

    public static function hmac(string $keyId, #[SensitiveParameter] string $secret): self
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('An HMAC secret needs at least 32 bytes.');
        }

        return new self($keyId, Algorithm::HmacSha256, $secret);
    }

    public function verificationKey(): VerificationKey
    {
        return $this->algorithm === Algorithm::HmacSha256
            ? VerificationKey::hmac($this->keyId, $this->secret)
            : VerificationKey::ed25519($this->keyId, substr($this->secret, SODIUM_CRYPTO_SIGN_SEEDBYTES));
    }

    public function sign(string $method, string $targetUri, string $contentType, string $body): array
    {
        $headers = ['Content-Type' => $contentType, 'Content-Digest' => ContentDigest::of($body)];

        $input = new InnerList(
            array_map(static fn (string $name): Item => new Item($name), self::COMPONENTS),
            [
                'created' => Carbon::now()->getTimestamp(),
                'keyid' => $this->keyId,
                'alg' => $this->algorithm->value,
                'tag' => self::TAG,
            ],
        );

        $base = SignatureBase::build(new SignedRequest($method, $targetUri, $headers, $body), $input)
            ?? throw new InvalidArgumentException('The request cannot be signed: it has non-ASCII parts.');

        return $headers + [
            'Signature-Input' => 'sig1='.Serializer::innerList($input),
            'Signature' => 'sig1='.Serializer::item(new Item(new ByteSequence($this->signature($base)))),
        ];
    }

    /** The raw signature over a signature base. */
    public function signature(string $base): string
    {
        if ($this->algorithm === Algorithm::HmacSha256) {
            return hash_hmac('sha256', $base, $this->secret, true);
        }

        return $this->secret !== ''
            ? sodium_crypto_sign_detached($base, $this->secret)
            : throw new InvalidArgumentException('Empty key.');
    }
}
