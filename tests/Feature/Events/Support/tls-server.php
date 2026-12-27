<?php

declare(strict_types=1);

// A TLS server for TlsTest: php tls-server.php <port> <pem with certificate and key>.

$arguments = $_SERVER['argv'] ?? [];

if (! is_array($arguments) || ! is_string($arguments[1] ?? null) || ! is_string($arguments[2] ?? null)) {
    exit(2);
}

$server = stream_socket_server(
    'tls://127.0.0.1:'.$arguments[1],
    context: stream_context_create(['ssl' => ['local_cert' => $arguments[2]]]),
);

if ($server === false) {
    exit(1);
}

echo "ready\n";

for (; ;) {
    // A client that refuses the certificate makes the handshake, and so the accept, fail.
    $connection = @stream_socket_accept($server, 60);

    if ($connection === false) {
        continue;
    }

    while (($line = fgets($connection)) !== false && rtrim($line) !== '') {
        // Headers; the client sends an empty body.
    }

    fwrite($connection, "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");
    fclose($connection);
}
