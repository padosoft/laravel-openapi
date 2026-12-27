<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Events\Support;

// Router of PHP's built-in server for the transport test.
$path = parse_url(is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);

if ($path === '/redirect') {
    header('Location: /echo', true, 302);
} elseif ($path === '/big') {
    echo str_repeat('a', 1_000_000);
} elseif ($path === '/slow') {
    sleep(2);
} elseif ($path === '/headers') {
    header('X-Big: '.str_repeat('a', 20_000));
} elseif (str_starts_with((string) $path, '/uri/')) {
    echo is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
} elseif ($path === '/echo') {
    header('Retry-After: 9');
    echo json_encode([$_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HOST'] ?? '', $_SERVER['HTTP_X_PROBE'] ?? '', file_get_contents('php://input')]);
} else {
    http_response_code(404);
}
