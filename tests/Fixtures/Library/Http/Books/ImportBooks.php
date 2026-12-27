<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use DateTimeImmutable;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Operations\Operation;
use Padosoft\OpenApi\Operations\OperationStatus;
use Padosoft\OpenApi\Operations\Progress;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ImportBooks\ImportBooksHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ImportBooks\ImportBooksInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\ImportBooks\ImportBooksReply;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;

final class ImportBooks implements ImportBooksHandler
{
    public function __construct(private readonly Probe $probe) {}

    public function handle(ImportBooksInput $input, RequestContext $context): ImportBooksReply
    {
        $this->probe->reached('books.import');

        return ImportBooksReply::accepted(new Operation(
            id: 'op_1',
            kind: 'books.import',
            status: OperationStatus::Queued,
            location: '/v1/operations/op_1',
            createdAt: new DateTimeImmutable('2026-12-27T11:00:00+01:00'),
            progress: new Progress('queued'),
            // Not declared by the schema of the result: it must not reach the caller.
            result: ['imported' => 0, 'internal_path' => '/srv/imports/1'],
        ));
    }
}
