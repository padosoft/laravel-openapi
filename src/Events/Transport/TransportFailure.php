<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Transport;

use RuntimeException;

/** No HTTP answer: a timeout, a refused connection, a TLS error. The message is a short code. */
final class TransportFailure extends RuntimeException {}
