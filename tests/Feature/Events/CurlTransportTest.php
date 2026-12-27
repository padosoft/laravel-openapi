<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\Target;
use Padosoft\OpenApi\Events\Testing\FakeResolver;
use Padosoft\OpenApi\Events\Transport\CurlTransport;
use Padosoft\OpenApi\Events\Transport\TransportFailure;
use Padosoft\OpenApi\Events\Transport\TransportResult;
use PHPUnit\Framework\TestCase;

/** The real cURL transport against a server on this machine. */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('no free port');
        self::$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':') ?: ':0', 1);
        fclose($socket);

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.self::$port, __DIR__.'/Support/server.php'],
            [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
        ) ?: self::fail('no server');

        for ($i = 0; $i < 100; $i++) {
            if (($connection = @fsockopen('127.0.0.1', self::$port)) !== false) {
                fclose($connection);

                return;
            }

            usleep(50_000);
        }

        self::fail('the server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    /** A name that does not exist: it connects only if the transport uses the given address. */
    private function send(string $path, int $limit = 1000, int $timeoutMs = 5000, string $address = '127.0.0.1'): TransportResult
    {
        $url = 'http://pinned.invalid:'.self::$port.$path;

        return (new CurlTransport($timeoutMs, 1000))->send(
            'POST', new Target($url, 'http', 'pinned.invalid', self::$port, [$address]), ['X-Probe' => 'yes'], 'the body', $limit,
        );
    }

    public function test_it_connects_to_the_checked_address_and_keeps_the_host_name(): void
    {
        $result = $this->send('/echo');

        self::assertSame(200, $result->status);
        self::assertSame(['POST', 'pinned.invalid:'.self::$port, 'yes', 'the body'], json_decode($result->body, true));
        self::assertSame('9', $result->headers['retry-after']);
    }

    public function test_it_ignores_proxies_from_the_environment(): void
    {
        putenv('http_proxy=http://127.0.0.1:1');

        try {
            self::assertSame(200, $this->send('/echo')->status);
        } finally {
            putenv('http_proxy');
        }
    }

    /** What is signed is the canonical URL: the request line must be exactly that. */
    public function test_it_sends_the_canonical_url_byte_for_byte(): void
    {
        $guard = new EndpointGuard(new FakeResolver(['pinned.test' => ['127.0.0.1']]), true);
        $target = $guard->inspect('http://pinned.test:'.self::$port."/uri/x/../it's/%2e/%41?name=o'brien&e=%c3%a9&s=a/../b");
        $result = (new CurlTransport(5000, 1000))->send('POST', $target, [], '', 1000);

        self::assertSame("/uri/it's/%41?name=o%27brien&e=%c3%a9&s=a/../b", $result->body);
        self::assertSame('http://pinned.test:'.self::$port.$result->body, $target->url);
    }

    public function test_it_tries_only_the_listed_addresses(): void
    {
        $url = 'http://pinned.invalid:'.self::$port.'/echo';
        $target = new Target($url, 'http', 'pinned.invalid', self::$port, ['::1', '127.0.0.1']);

        self::assertSame(200, (new CurlTransport(5000, 2000))->send('POST', $target, [], '', 1000)->status);
    }

    public function test_it_speaks_only_the_protocol_of_the_target(): void
    {
        $url = 'http://pinned.invalid:'.self::$port.'/echo';

        $this->expectException(TransportFailure::class);
        (new CurlTransport(5000, 1000))->send('POST', new Target($url, 'https', 'pinned.invalid', self::$port, ['127.0.0.1']), [], '', 1000);
    }

    /** The address written in the URL is not the pinned one: whatever made it so, it is noticed. */
    public function test_a_connection_to_another_address_than_the_checked_one_is_a_failure(): void
    {
        $url = 'http://127.0.0.1:'.self::$port.'/echo';

        $this->expectExceptionObject(new TransportFailure('unexpected_address'));
        (new CurlTransport(5000, 1000))->send('POST', new Target($url, 'http', 'pinned.invalid', self::$port, ['10.255.255.1']), [], '', 1000);
    }

    public function test_it_does_not_follow_redirects(): void
    {
        $result = $this->send('/redirect');

        self::assertSame(302, $result->status);
        self::assertSame('', $result->body);
    }

    public function test_it_reads_a_limited_answer(): void
    {
        $result = $this->send('/big', 100);

        self::assertSame(100, strlen($result->body));
        self::assertTrue($result->truncated);
    }

    public function test_a_slow_answer_times_out(): void
    {
        $this->expectExceptionObject(new TransportFailure('timeout'));
        $this->send('/slow', timeoutMs: 300);
    }

    public function test_huge_headers_are_cut(): void
    {
        $this->expectExceptionObject(new TransportFailure('headers_too_large'));
        $this->send('/headers');
    }

    public function test_a_refused_connection_is_reported_without_details(): void
    {
        $this->expectException(TransportFailure::class);
        (new CurlTransport(1000, 500))->send('POST', new Target('http://pinned.invalid:1/', 'http', 'pinned.invalid', 1, ['127.0.0.1']), [], '', 10);
    }
}
