<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Events;

use Illuminate\Support\Carbon;
use Padosoft\OpenApi\Events\EventReader;
use Padosoft\OpenApi\Events\Signature\Base64Url;
use Padosoft\OpenApi\Events\Signature\ContentDigest;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Signature\HttpVerifier;
use Padosoft\OpenApi\Events\Signature\KeySet;
use Padosoft\OpenApi\Events\Signature\SignatureBase;
use Padosoft\OpenApi\Events\Signature\SignedRequest;
use Padosoft\OpenApi\Events\Signature\VerificationKey;
use Padosoft\OpenApi\Events\StructuredFields\ByteSequence;
use Padosoft\OpenApi\Events\StructuredFields\InnerList;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type Vector array{name: string, keyid: string, alg: string, valid: bool,
 *     request: array{method: string, targetUri: string, headers: array<string, string|list<string>>},
 *     signatureInput: string, signature: string, signatureBase?: string}
 * @phpstan-type Vectors array{keys: array<string, array<string, string>>, cases: list<Vector>}
 */
final class RfcVectorsTest extends TestCase
{
    /** @return Vectors */
    private static function vectors(): array
    {
        /** @var Vectors */
        return json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Vectors/rfc9421-signatures.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{Vector}> */
    public static function signatures(): iterable
    {
        foreach (self::vectors()['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param Vector $case */
    #[DataProvider('signatures')]
    public function test_rfc_9421_signature(array $case): void
    {
        $jwk = self::vectors()['keys'][$case['keyid']];
        $key = $case['alg'] === 'ed25519'
            ? VerificationKey::ed25519($case['keyid'], (string) Base64Url::decode($jwk['x']))
            : VerificationKey::hmac($case['keyid'], (string) base64_decode($jwk['base64'], true));

        $request = new SignedRequest($case['request']['method'], $case['request']['targetUri'], $case['request']['headers'], '');
        $input = current(Parser::dictionary($case['signatureInput']));
        $signature = current(Parser::dictionary($case['signature']));
        self::assertInstanceOf(InnerList::class, $input);
        self::assertInstanceOf(Item::class, $signature);
        self::assertInstanceOf(ByteSequence::class, $signature->value);

        $base = SignatureBase::build($request, $input);
        self::assertNotNull($base);

        if (isset($case['signatureBase'])) {
            self::assertSame($case['signatureBase'], $base);
        }

        self::assertSame($case['valid'], $key->verifies($base, $signature->value->bytes));

        // Both algorithms are deterministic, so signing must give the RFC's bytes.
        if (isset($case['signatureBase'])) {
            $signer = $case['alg'] === 'ed25519'
                ? HttpSigner::ed25519($case['keyid'], (string) Base64Url::decode($jwk['d']))
                : HttpSigner::hmac($case['keyid'], (string) base64_decode($jwk['base64'], true));
            self::assertSame(base64_encode($signature->value->bytes), base64_encode($signer->signature($base)));
        }
    }

    public function test_rfc_9530_digests(): void
    {
        /** @var array{cases: list<array{name: string, content: string, algorithm: string, contentDigest: string}>} $vectors */
        $vectors = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Vectors/rfc9530-digests.json'), true, 16, JSON_THROW_ON_ERROR);

        foreach ($vectors['cases'] as $case) {
            self::assertSame($case['contentDigest'], ContentDigest::of($case['content'], $case['algorithm']), $case['name']);
            self::assertTrue(ContentDigest::matches($case['contentDigest'], $case['content']), $case['name']);
            self::assertFalse(ContentDigest::matches($case['contentDigest'], $case['content'].' '), $case['name']);
        }

        self::assertFalse(ContentDigest::matches('md5=:Sd/dVLAcvNLSq16eXua5uQ==:', '{"hello": "world"}'));
        self::assertFalse(ContentDigest::matches('sha-256=abc', 'x'));
        // One right and one wrong digest is a mismatch.
        self::assertFalse(ContentDigest::matches(ContentDigest::of('a').', sha-512=:AAAA:', 'a'));
    }

    /** Signed by the TypeScript package: the other direction of the same promise. */
    public function test_typescript_webhook_vector(): void
    {
        /** @var array{key: array{kid: string, d: string, x: string}, created: int, method: string, targetUri: string, contentType: string, body: string, headers: array<string, string>} $vector */
        $vector = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Vectors/typescript-webhook.json'), true, 16, JSON_THROW_ON_ERROR);

        Carbon::setTestNow(Carbon::createFromTimestamp($vector['created']));

        try {
            $public = VerificationKey::ed25519($vector['key']['kid'], (string) Base64Url::decode($vector['key']['x']));
            $verified = (new HttpVerifier(new KeySet($public)))->verify(
                new SignedRequest($vector['method'], $vector['targetUri'], $vector['headers'], $vector['body']),
            );
            self::assertSame($vector['key']['kid'], $verified->keyId);

            $event = EventReader::single($vector['body']);
            self::assertSame(['com.example.release.published.v2', 2], [$event->type, $event->hopCount]);
            self::assertSame($vector['body'], $event->toJson());

            $signer = HttpSigner::ed25519($vector['key']['kid'], (string) Base64Url::decode($vector['key']['d']));
            self::assertSame($vector['headers'], $signer->sign($vector['method'], $vector['targetUri'], $vector['contentType'], $vector['body']));
        } finally {
            Carbon::setTestNow();
        }
    }

    /** The file the TypeScript package also reads: what this package signs. */
    public function test_padosoft_webhook_vector(): void
    {
        /** @var array{key: array{kid: string, d: string}, created: int, method: string, targetUri: string, contentType: string, body: string, headers: array<string, string>} $vector */
        $vector = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Vectors/padosoft-webhook.json'), true, 16, JSON_THROW_ON_ERROR);

        Carbon::setTestNow(Carbon::createFromTimestamp($vector['created']));

        try {
            $signer = HttpSigner::ed25519($vector['key']['kid'], (string) Base64Url::decode($vector['key']['d']));
            self::assertSame($vector['headers'], $signer->sign($vector['method'], $vector['targetUri'], $vector['contentType'], $vector['body']));
        } finally {
            Carbon::setTestNow();
        }
    }
}
