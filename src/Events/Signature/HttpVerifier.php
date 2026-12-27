<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

use Illuminate\Support\Carbon;
use Padosoft\OpenApi\Events\StructuredFields\ByteSequence;
use Padosoft\OpenApi\Events\StructuredFields\InnerList;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\MalformedField;
use Padosoft\OpenApi\Events\StructuredFields\Parser;

/**
 * Verifies webhook signatures, in the order of the specification: size, covered components,
 * algorithm of the key, age, digest, signature.
 */
final readonly class HttpVerifier implements EventVerifier
{
    private const MAX_FIELD_LENGTH = 4096;

    /** Signatures with our tag that are tried before giving up. */
    private const MAX_SIGNATURES = 4;

    public function __construct(
        private KeyResolver $keys,
        private int $maxBytes = 1_048_576,
        private int $tolerance = 300,
    ) {}

    public function verify(SignedRequest $request): VerifiedSignature
    {
        if (strlen($request->body) > $this->maxBytes) {
            throw new SignatureRejected(Rejection::TooLarge);
        }

        $inputField = $request->header('signature-input');
        $signatureField = $request->header('signature');

        if ($inputField === null || $signatureField === null) {
            throw new SignatureRejected(Rejection::Missing);
        }

        if (strlen($inputField) > self::MAX_FIELD_LENGTH || strlen($signatureField) > self::MAX_FIELD_LENGTH) {
            throw new SignatureRejected(Rejection::Malformed);
        }

        try {
            $inputs = Parser::dictionary($inputField);
            $signatures = Parser::dictionary($signatureField);
        } catch (MalformedField) {
            throw new SignatureRejected(Rejection::Malformed);
        }

        $failure = new SignatureRejected(Rejection::Tag);
        $tried = 0;

        foreach ($inputs as $label => $input) {
            if (! $input instanceof InnerList || ($input->parameters['tag'] ?? null) !== HttpSigner::TAG) {
                continue;
            }

            if (++$tried > self::MAX_SIGNATURES) {
                break;
            }

            try {
                return $this->check($request, $input, $signatures[$label] ?? null);
            } catch (SignatureRejected $rejected) {
                $failure = $rejected;
            }
        }

        throw $failure;
    }

    private function check(SignedRequest $request, InnerList $input, Item|InnerList|null $signature): VerifiedSignature
    {
        if (! $signature instanceof Item || ! $signature->value instanceof ByteSequence) {
            throw new SignatureRejected(Rejection::Malformed);
        }

        $covered = array_map(static fn (Item $item): mixed => $item->value, $input->items);

        if (array_diff(HttpSigner::COMPONENTS, array_filter($covered, is_string(...))) !== []) {
            throw new SignatureRejected(Rejection::Components);
        }

        $keyId = $input->parameters['keyid'] ?? null;
        $created = $input->parameters['created'] ?? null;
        $expires = $input->parameters['expires'] ?? null;

        if (! is_string($keyId) || ! is_int($created) || ($expires !== null && ! is_int($expires))) {
            throw new SignatureRejected(Rejection::Malformed);
        }

        $key = $this->keys->find($keyId) ?? throw new SignatureRejected(Rejection::UnknownKey, $keyId);

        if (($input->parameters['alg'] ?? null) !== $key->algorithm->value) {
            throw new SignatureRejected(Rejection::Algorithm, $keyId);
        }

        $now = Carbon::now()->getTimestamp();

        if (abs($now - $created) > $this->tolerance || ($expires !== null && $expires < $now)) {
            throw new SignatureRejected(Rejection::Stale, $keyId);
        }

        if (! ContentDigest::matches($request->header('content-digest') ?? '', $request->body)) {
            throw new SignatureRejected(Rejection::Digest, $keyId);
        }

        $base = SignatureBase::build($request, $input);

        if ($base === null || ! $key->verifies($base, $signature->value->bytes)) {
            throw new SignatureRejected(Rejection::Signature, $keyId);
        }

        return new VerifiedSignature($keyId, $created);
    }
}
