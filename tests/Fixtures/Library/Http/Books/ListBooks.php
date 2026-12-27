<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Padosoft\OpenApi\Data\Missing;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ListBooks\ListBooksReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\BookPage;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;

final class ListBooks implements ListBooksHandler
{
    public function __construct(private readonly Books $books, private readonly Probe $probe) {}

    public function handle(ListBooksInput $input, RequestContext $context): ListBooksReply
    {
        $this->probe->reached('books.list');
        $page = $context->page();
        $query = $this->books->query()->where('tenant', $context->tenant->id)->orderBy('id');

        if ($input->query->status !== Missing::Value) {
            $query->whereIn('status', $input->query->status);
        }

        if ($input->query->title !== Missing::Value) {
            $query->where('title', 'like', '%'.$input->query->title.'%');
        }

        if ($page->position !== null) {
            $query->where('id', '>', $page->position['id'] ?? '');
        }

        $rows = $query->limit($page->limit + 1)->get()->all();
        $items = array_map($this->books->book(...), array_slice(array_values($rows), 0, $page->limit));
        $last = $items === [] ? null : $items[count($items) - 1];

        return ListBooksReply::ok(new BookPage(
            $items,
            count($rows) > $page->limit && $last !== null ? $page->cursorAfter(['id' => $last->id]) : null,
        ));
    }
}
