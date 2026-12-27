<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Transport;

use CurlHandle;
use Padosoft\OpenApi\Events\Security\Target;

/**
 * cURL with the name resolution fixed to the checked addresses, no proxy, no redirects,
 * short timeouts and a limit on the answer.
 */
final readonly class CurlTransport implements WebhookTransport
{
    private const MAX_HEADER_BYTES = 16384;

    public function __construct(private int $timeoutMs = 10_000, private int $connectTimeoutMs = 5_000) {}

    public function send(string $method, Target $target, array $headers, string $body, int $maxResponseBytes): TransportResult
    {
        $handle = curl_init();

        if (! $handle instanceof CurlHandle || $target->url === '' || $method === '') {
            throw new TransportFailure('curl_unavailable');
        }

        $received = '';
        $truncated = false;
        $responseHeaders = [];
        $headerBytes = 0;

        $lines = ['Expect:', 'User-Agent: padosoft-openapi-webhooks'];

        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }

        $options = [
            CURLOPT_URL => $target->url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            // The whole security of this class: the name is never looked up again.
            CURLOPT_RESOLVE => [$target->host.':'.$target->port.':'.implode(',', array_map(
                static fn (string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip,
                $target->addresses,
            ))],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => $this->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $_, string $line) use (&$responseHeaders, &$headerBytes): int {
                $headerBytes += strlen($line);
                $parts = explode(':', $line, 2);

                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $headerBytes > self::MAX_HEADER_BYTES ? 0 : strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $_, string $chunk) use (&$received, &$truncated, $maxResponseBytes): int {
                $room = $maxResponseBytes - strlen($received);
                $received .= substr($chunk, 0, max(0, $room));

                if (strlen($chunk) > $room) {
                    $truncated = true;

                    return 0; // Stops the transfer.
                }

                return strlen($chunk);
            },
        ];

        if ($method !== 'GET') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        // Only these two protocols, whatever the URL says.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = $target->scheme === 'https' ? 'https' : 'http';
        } else {
            $options[CURLOPT_PROTOCOLS] = $target->scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP;
        }

        if (! curl_setopt_array($handle, $options)) {
            throw new TransportFailure('curl_options');
        }

        curl_exec($handle);

        $error = curl_errno($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $connected = curl_getinfo($handle, CURLINFO_PRIMARY_IP);

        if ($connected !== '' && ! in_array(
            @inet_pton($connected),
            array_map(static fn (string $ip): string|false => inet_pton($ip), $target->addresses),
            true,
        )) {
            throw new TransportFailure('unexpected_address');
        }

        if ($headerBytes > self::MAX_HEADER_BYTES) {
            throw new TransportFailure('headers_too_large');
        }

        // Once the status line and headers arrived the answer counts, even if its body did not.
        if ($status < 200) {
            throw new TransportFailure(match ($error) {
                CURLE_OPERATION_TIMEDOUT => 'timeout',
                CURLE_COULDNT_CONNECT => 'connection_refused',
                CURLE_SSL_CONNECT_ERROR, 60 => 'tls_error', // 60: the certificate did not verify.
                default => 'curl_error_'.$error,
            });
        }

        return new TransportResult($status, $responseHeaders, $received, $truncated);
    }
}
