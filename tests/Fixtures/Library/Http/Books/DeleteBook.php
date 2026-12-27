<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\DeleteBook\DeleteBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\DeleteBook\DeleteBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\DeleteBook\DeleteBookReply;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;

final class DeleteBook implements DeleteBookHandler
{
    public function __construct(private readonly Books $books, private readonly Probe $probe) {}

    public function handle(DeleteBookInput $input, RequestContext $context): DeleteBookReply
    {
        $this->probe->reached('books.delete');

        if ($this->books->query()->where('id', $input->params->bookId)->where('revision', $context->subject()->revision)->delete() !== 1) {
            throw Problems::preconditionFailed();
        }

        return DeleteBookReply::noContent();
    }
}
