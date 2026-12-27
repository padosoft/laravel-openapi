<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use Closure;
use Illuminate\Support\LazyCollection;

/**
 * A list an endpoint returns a page at a time. Nothing is asked until it is read, and reading it
 * again asks again.
 *
 * @template TPage
 * @template TItem
 */
final readonly class Pages
{
    /**
     * @param  Closure(?string): Result<TPage>  $fetch  Gets the page at a cursor; null for the first.
     * @param  Closure(TPage): array<TItem>  $itemsOf
     * @param  Closure(TPage): ?string  $nextOf
     * @param  string|null  $start  The cursor the caller began at.
     */
    public function __construct(
        private string $endpointId,
        private Closure $fetch,
        private Closure $itemsOf,
        private Closure $nextOf,
        private ?string $start = null,
    ) {}

    /** @return Result<TPage> */
    public function first(): Result
    {
        return ($this->fetch)(null);
    }

    /**
     * Reading throws `ConnectionError` when the server repeats a cursor, which would never end.
     *
     * @return LazyCollection<int, TPage>
     */
    public function pages(): LazyCollection
    {
        return new LazyCollection(function () {
            $cursor = null;
            $seen = $this->start === null ? [] : [$this->start => true];

            while (true) {
                $page = ($this->fetch)($cursor)->data;
                yield $page;
                $cursor = ($this->nextOf)($page);

                if ($cursor === null || $cursor === '') {
                    return;
                }

                if (isset($seen[$cursor])) {
                    throw new ConnectionError($this->endpointId, ConnectionError::UNEXPECTED_ANSWER, "The server repeated the cursor \"$cursor\".");
                }

                $seen[$cursor] = true;
            }
        });
    }

    /** @return LazyCollection<int, TItem> */
    public function items(): LazyCollection
    {
        return new LazyCollection(function () {
            foreach ($this->pages() as $page) {
                foreach (($this->itemsOf)($page) as $item) {
                    yield $item;
                }
            }
        });
    }
}
