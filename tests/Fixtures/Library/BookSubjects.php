<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library;

use Padosoft\OpenApi\Contracts\SubjectResolver;
use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Policy\Subject;

final class BookSubjects implements SubjectResolver
{
    public function __construct(private readonly Books $books) {}

    public function resolve(string $id, Actor $actor, Tenant $tenant): ?Subject
    {
        $book = $this->books->find($id, $tenant->id);

        return $book === null ? null : new Subject('book', $id, $book->revision, record: $book);
    }
}
