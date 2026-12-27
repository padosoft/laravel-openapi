<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

use RuntimeException;

/** The URL may not be called. The message names the rule, never the URL. */
final class UnsafeTarget extends RuntimeException {}
