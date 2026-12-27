<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Events;

use Illuminate\Support\Carbon;
use Padosoft\OpenApi\Events\Signature\HttpSigner;
use Padosoft\OpenApi\Events\Signature\HttpVerifier;
use Padosoft\OpenApi\Events\Signature\KeySet;
use Padosoft\OpenApi\Events\Signature\Rejection;
use Padosoft\OpenApi\Events\Signature\SignatureRejected;
use Padosoft\OpenApi\Events\Signature\SignedRequest;
use Padosoft\OpenApi\Events\Testing\Webhooks;
use PHPUnit\Framework\TestCase;

final class VerifierTest extends TestCase
{
    private const URL = 'https://hooks.example.test/in?b=2&a=1';

    private const BODY = '{"a":1}';

    private HttpSigner $signer;

    private HttpVerifier $verifier;

    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->signer = Webhooks::key('2026-12')['signer'];
        $this->verifier = new HttpVerifier(new KeySet($this->signer->verificationKey()), maxBytes: 100);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /** @param array<string, string> $headers */
    private function refused(array $headers, string $url = self::URL, string $body = self::BODY, string $method = 'POST'): ?Rejection
    {
        try {
            $this->verifier->verify(new SignedRequest($method, $url, $headers, $body));

            return null;
        } catch (SignatureRejected $rejected) {
            return $rejected->reason;
        }
    }

    /** @return array<string, string> */
    private function signed(?HttpSigner $signer = null): array
    {
        return ($signer ?? $this->signer)->sign('POST', self::URL, 'application/cloudevents+json', self::BODY);
    }

    public function test_every_kind_of_tampering_is_refused(): void
    {
        $headers = $this->signed();

        self::assertNull($this->refused($headers));
        self::assertSame(Rejection::Digest, $this->refused($headers, body: '{"a":2}'));
        self::assertSame(Rejection::Signature, $this->refused($headers, url: 'https://hooks.example.test/in?a=1&b=2'));
        self::assertSame(Rejection::Signature, $this->refused($headers, method: 'PUT'));
        self::assertSame(Rejection::Signature, $this->refused(['Content-Type' => 'text/plain'] + $headers));
        self::assertSame(Rejection::TooLarge, $this->refused($headers, body: str_repeat('x', 101)));
        self::assertSame(Rejection::Missing, $this->refused([]));
        self::assertSame(Rejection::Malformed, $this->refused(['Signature-Input' => 'sig1=('] + $headers));
        self::assertSame(Rejection::Malformed, $this->refused(['Signature' => 'other=:AA==:'] + $headers));

        $change = fn (string $from, string $to): array => ['Signature-Input' => str_replace($from, $to, $headers['Signature-Input'])] + $headers;

        self::assertSame(Rejection::Components, $this->refused($change(' "content-digest"', '')));
        self::assertSame(Rejection::Tag, $this->refused($change('padosoft-webhook', 'something-else')));
        self::assertSame(Rejection::UnknownKey, $this->refused($change('2026-12"', '1999"')));
        self::assertSame(Rejection::Algorithm, $this->refused($change('alg="ed25519"', 'alg="hmac-sha256"')));
        self::assertSame(Rejection::Algorithm, $this->refused($change(';alg="ed25519"', '')));
    }

    public function test_created_must_be_within_five_minutes_either_way(): void
    {
        $headers = $this->signed();

        foreach ([300 => null, -300 => null, 301 => Rejection::Stale, -301 => Rejection::Stale] as $offset => $expected) {
            Carbon::setTestNow(Carbon::parse('2026-12-27 10:00:00')->addSeconds($offset));
            self::assertSame($expected, $this->refused($headers), (string) $offset);
        }
    }

    public function test_two_keys_are_valid_during_a_rotation_and_one_of_two_signatures_is_enough(): void
    {
        $next = Webhooks::key('2027-01')['signer'];
        self::assertSame(Rejection::UnknownKey, $this->refused($this->signed($next)));

        $old = $this->signed();
        $new = $this->signed($next);
        $both = [
            'Signature-Input' => $new['Signature-Input'].', '.str_replace('sig1=', 'sig2=', $old['Signature-Input']),
            'Signature' => $new['Signature'].', '.str_replace('sig1=', 'sig2=', $old['Signature']),
        ] + $old;
        self::assertNull($this->refused($both));

        $this->verifier = new HttpVerifier(new KeySet($this->signer->verificationKey(), $next->verificationKey()));
        self::assertNull($this->refused($this->signed()));
        self::assertNull($this->refused($this->signed($next)));
    }

    public function test_hmac_and_jwk_sets(): void
    {
        $hmac = HttpSigner::hmac('shared', str_repeat('k', 32));
        $this->verifier = new HttpVerifier(new KeySet($hmac->verificationKey()));
        self::assertNull($this->refused($this->signed($hmac)));
        self::assertSame(Rejection::Signature, $this->refused($this->signed(HttpSigner::hmac('shared', str_repeat('x', 32)))));

        // A secret is never published and never accepted from a fetched set.
        self::assertSame('{"keys":[]}', (new KeySet($hmac->verificationKey()))->toPublicJwkSet());
        $set = '{"keys":[{"kty":"oct","kid":"shared","k":"'.str_repeat('a', 43).'"},{"kty":"RSA","kid":"r"},5]}';
        self::assertNull(KeySet::fromJwkSet($set)->find('shared'));
        self::assertNotNull(KeySet::fromJwkSet($set, allowSecrets: true)->find('shared'));
    }
}
