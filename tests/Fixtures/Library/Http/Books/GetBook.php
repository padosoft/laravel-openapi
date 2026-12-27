<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookReply;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;

final class GetBook implements GetBookHandler
{
    public function __construct(private readonly Books $books, private readonly Probe $probe) {}

    public function handle(GetBookInput $input, RequestContext $context): GetBookReply
    {
        $this->probe->reached('books.get');

        return GetBookReply::ok($this->books->find($input->params->bookId, $context->tenant->id) ?? throw Problems::notFound());
    }
}
