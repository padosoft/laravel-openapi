<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Pagination;

/** The page the caller asked for. */
final readonly class PageRequest
{
    /** @param array<string, int|float|string|bool|null>|null $position Sort position of the last item seen. Null on the first page. */
    public function __construct(
        public int $limit,
        public ?array $position,
        private string $listHash,
        private string $filterHash,
        private CursorCodec $codec,
    ) {}

    /**
     * The `next_cursor` for a page that ends at this position.
     *
     * @param  array<string, int|float|string|bool|null>  $position
     */
    public function cursorAfter(array $position): string
    {
        return $this->codec->encode($position, $this->listHash, $this->filterHash);
    }
}
