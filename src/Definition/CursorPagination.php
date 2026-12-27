<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** Wire names and limits of a cursor paged list. */
final readonly class CursorPagination
{
    public function __construct(
        public string $cursorParameter = 'cursor',
        public string $limitParameter = 'limit',
        public string $nextField = 'next_cursor',
        public int $defaultLimit = 25,
        public int $maxLimit = 100,
    ) {}
}
