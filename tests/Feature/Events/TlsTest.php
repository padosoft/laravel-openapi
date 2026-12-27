<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\TestCase;

/**
 * The certificate checks of the real transport, against a server on this machine with a
 * self-signed certificate made here. Which authorities are trusted is fixed when PHP starts,
 * so every request is made by a PHP of its own.
 */
final class TlsTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $directory = '';

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openapi-tls-'.bin2hex(random_bytes(8));
        mkdir(self::$directory);

        $config = self::$directory.'/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=DNS:pinned.invalid\nbasicConstraints=critical,CA:TRUE\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext', 'private_key_bits' => 2048];

        $key = openssl_pkey_new($options);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $request = openssl_csr_new(['commonName' => 'pinned.invalid'], $key, $options);
        self::assertInstanceOf(OpenSSLCertificateSigningRequest::class, $request);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key); // Passed by reference above.
        $certificate = openssl_csr_sign($request, null, $key, 2, $options);
        self::assertInstanceOf(OpenSSLCertificate::class, $certificate);
        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $private, null, $options);
        self::assertIsString($pem);
        self::assertIsString($private);
        file_put_contents(self::$directory.'/ca.pem', $pem);
        file_put_contents(self::$directory.'/server.pem', $pem.$private);

        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('no free port');
        self::$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':') ?: ':0', 1);
        fclose($socket);

        self::$server = proc_open(
            [PHP_BINARY, __DIR__.'/Support/tls-server.php', (string) self::$port, self::$directory.'/server.pem'],
            [1 => ['pipe', 'w'], 2 => ['file', self::$directory.'/server.log', 'w']],
            $pipes,
        ) ?: self::fail('no server');

        self::assertSame("ready\n", fgets($pipes[1]), (string) file_get_contents(self::$directory.'/server.log'));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }

        array_map(unlink(...), glob(self::$directory.'/*') ?: []);
        rmdir(self::$directory);
    }

    /** The status, or why there was none. */
    private function send(string $host, bool $trusted): string
    {
        $ca = self::$directory.'/ca.pem';
        $ini = $trusted ? ['-d', "curl.cainfo=$ca", '-d', "openssl.cafile=$ca"] : [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', ...$ini, __DIR__.'/Support/tls-client.php', $host, (string) self::$port],
            [1 => ['pipe', 'w'], 2 => ['file', self::$directory.'/client.log', 'w']],
            $pipes,
        ) ?: self::fail('no client');
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $output;
    }

    public function test_the_certificate_must_be_trusted_and_name_the_host(): void
    {
        self::assertSame('204', $this->send('pinned.invalid', trusted: true), 'the server and its certificate work');
        self::assertSame('tls_error', $this->send('pinned.invalid', trusted: false), 'self-signed');
        self::assertSame('tls_error', $this->send('other.invalid', trusted: true), 'another name');
    }
}
