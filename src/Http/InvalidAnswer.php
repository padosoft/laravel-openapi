<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use RuntimeException;

/** The application's answer does not match the definition. The caller gets `internal_error`. */
final class InvalidAnswer extends RuntimeException {}
