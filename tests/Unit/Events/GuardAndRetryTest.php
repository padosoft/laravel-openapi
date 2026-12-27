<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Events;

use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\IpAddress;
use Padosoft\OpenApi\Events\Security\UnresolvableTarget;
use Padosoft\OpenApi\Events\Security\UnsafeTarget;
use Padosoft\OpenApi\Events\Sender\Outcome;
use Padosoft\OpenApi\Events\Sender\RetryPolicy;
use Padosoft\OpenApi\Events\Testing\FakeResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuardAndRetryTest extends TestCase
{
    private function guard(bool $local = false): EndpointGuard
    {
        return new EndpointGuard(new FakeResolver([
            'ok.example' => ['93.184.216.34', '2606:4700::1111'],
            'mixed.example' => ['93.184.216.34', '10.0.0.1'],
            'private.example' => ['192.168.1.1'],
            'mapped.example' => ['::ffff:127.0.0.1'],
            'metadata.example' => ['169.254.169.254'],
            'localhost' => ['127.0.0.1'],
            'dev.test' => ['172.18.0.2'],
        ]), $local);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafe(): iterable
    {
        $urls = [
            'http://ok.example/', 'ftp://ok.example/', 'https://user:pw@ok.example/', 'https://ok.example@127.0.0.1/',
            'https://ok.example/#x', 'https://ok.example\\@127.0.0.1/', 'https://ok.example /', "https://ok.example/\r\nHost: x",
            'https://ok.example:0/', 'https://ok.example:70000/', 'https://ok.example./', 'https://a..b/', 'https://%31%32%37.0.0.1/',
            'https://127.0.0.1/', 'https://10.1.2.3/', 'https://0.0.0.0/', 'https://100.64.0.1/', 'https://169.254.169.254/',
            'https://172.31.255.255/', 'https://192.0.0.8/', 'https://198.18.0.1/', 'https://224.0.0.1/', 'https://255.255.255.255/',
            'https://168.63.129.16/', 'https://2130706433/', 'https://0x7f000001/', 'https://0x7f.1/', 'https://0177.0.0.1/',
            'https://127.1/', 'https://1.2.3.04/', 'https://[::1]/', 'https://[::]/', 'https://[::ffff:127.0.0.1]/',
            'https://[::ffff:93.184.216.34]/', 'https://[0:0:0:0:0:ffff:a00:1]/', 'https://[::127.0.0.1]/',
            'https://[64:ff9b::7f00:1]/', 'https://[2002:7f00:1::]/', 'https://[2001::1]/', 'https://[2001:db8::1]/',
            'https://[fc00::1]/', 'https://[fd00:ec2::254]/', 'https://[fe80::1]/', 'https://[fe80::1%25eth0]/',
            'https://[ff02::1]/', 'https://localhost/', 'https://app.localhost/', 'https://mixed.example/',
            'https://private.example/', 'https://mapped.example/', 'https://metadata.example/',
        ];

        foreach ($urls as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('unsafe')]
    public function test_unsafe_urls_are_refused(string $url): void
    {
        $this->expectException(UnsafeTarget::class);
        $this->guard()->inspect($url);
    }

    public function test_a_public_address_gives_a_canonical_url_and_the_checked_addresses(): void
    {
        $target = $this->guard()->inspect('HTTPS://OK.example:443?b=2&a=%2F');

        self::assertSame('https://ok.example/?b=2&a=%2F', $target->url);
        self::assertSame(['93.184.216.34', '2606:4700::1111'], $target->addresses);
        self::assertSame(443, $target->port);
        self::assertSame('https://[2606:4700::1111]:8443/h', $this->guard()->inspect('https://[2606:4700:0::1111]:8443/h')->url);
        self::assertTrue(IpAddress::isPublic('8.8.8.8'));
        self::assertFalse(IpAddress::isPublic('nonsense'));
    }

    public function test_development_setting_allows_local_but_never_link_local_or_plain_http_to_the_internet(): void
    {
        self::assertSame('http://localhost:8000/x', $this->guard(true)->inspect('http://localhost:8000/x')->url);
        self::assertSame(['172.18.0.2'], $this->guard(true)->inspect('http://dev.test/')->addresses);
        self::assertSame(['::1'], $this->guard(true)->inspect('https://[::1]/')->addresses);

        foreach (['http://ok.example/', 'http://169.254.169.254/', 'https://[fd00:ec2::254]/', 'https://[::ffff:127.0.0.1]/', 'http://mixed.example/'] as $url) {
            try {
                $this->guard(true)->inspect($url);
                self::fail($url);
            } catch (UnsafeTarget) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unknown_host_is_a_passing_problem(): void
    {
        $this->expectException(UnresolvableTarget::class);
        $this->guard()->inspect('https://nowhere.example/');
    }

    public function test_retry_schedule(): void
    {
        $policy = new RetryPolicy;
        $now = 1000;
        $attempts = 0;
        $waits = [];

        while (($next = $policy->next(Outcome::ServerError, ++$attempts, 0, 1000, $now)) !== null) {
            $waits[] = $next - $now;
            $now = $next;
        }

        self::assertSame([60, 300, 900, 3600, 10800, 21600, 43200], array_slice($waits, 0, 7));
        self::assertSame(259_200, array_sum($waits), 'three days, the last attempt at the deadline');
        self::assertNull($policy->next(Outcome::Rejected, 4, 4, 0, 10));
        self::assertNotNull($policy->next(Outcome::Rejected, 3, 3, 0, 10));
        self::assertSame(10 + 120, $policy->next(Outcome::Throttled, 1, 0, 0, 10, 120));
        self::assertSame(15, $policy->next(Outcome::Throttled, 1, 0, 0, 10, 0));
        self::assertSame(259_200, $policy->next(Outcome::Throttled, 1, 0, 0, 10, 10_000_000));
    }
}
