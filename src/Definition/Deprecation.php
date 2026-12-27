<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** Both dates are read as UTC unless they carry an offset. */
final readonly class Deprecation
{
    /**
     * @param  string  $since  Date or RFC 3339 time from which the endpoint is deprecated.
     * @param  ?string  $sunset  Date or RFC 3339 time after which it may stop answering.
     * @param  ?string  $link  Page that explains the change.
     */
    public function __construct(
        public string $since,
        public ?string $sunset = null,
        public ?string $replacement = null,
        public ?string $reason = null,
        public ?string $link = null,
    ) {}
}
