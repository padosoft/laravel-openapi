<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Security;

use RuntimeException;

/** The host has no address right now. Trying later may work. */
final class UnresolvableTarget extends RuntimeException {}
