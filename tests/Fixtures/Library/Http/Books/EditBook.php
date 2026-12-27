<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Padosoft\OpenApi\Concurrency\MergePatch;
use Padosoft\OpenApi\Data\Hydrator;
use Padosoft\OpenApi\Data\Serializer;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Book;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;
use stdClass;

final class EditBook implements EditBookHandler
{
    public function __construct(
        private readonly Books $books,
        private readonly Probe $probe,
        private readonly Serializer $serializer,
        private readonly Hydrator $hydrator,
    ) {}

    public function handle(EditBookInput $input, RequestContext $context): EditBookReply
    {
        $current = $context->subject()->record;
        assert($current instanceof Book);

        $merged = MergePatch::apply($this->serializer->toWire($current), $context->body);
        assert($merged instanceof stdClass);

        // A merge patch removes a member set to null; these fields are always present.
        $merged->subtitle ??= null;
        $merged->published_on ??= null;
        $merged->revision = $current->revision + 1;
        $next = $this->hydrator->hydrate(Book::class, $merged);

        $this->probe->reached('books.edit');

        if (! $this->books->update($next, $current->revision)) {
            throw Problems::preconditionFailed($this->books->find($current->id)?->revision);
        }

        return EditBookReply::ok($next);
    }
}
