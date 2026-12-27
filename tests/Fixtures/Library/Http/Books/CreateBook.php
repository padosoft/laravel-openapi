<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Illuminate\Support\Str;
use Padosoft\OpenApi\Data\Missing;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Book;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\BookStatus;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;

final class CreateBook implements CreateBookHandler
{
    public function __construct(private readonly Books $books, private readonly Probe $probe) {}

    public function isbnChecksum(CreateBookInput $input, RequestContext $context): array
    {
        $sum = 0;

        foreach (str_split($input->body->isbn) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }

        return $sum % 10 === 0 ? [] : [new Issue('/body/isbn', 'invalid_checksum', 'The ISBN check digit is wrong.')];
    }

    public function handle(CreateBookInput $input, RequestContext $context): CreateBookReply
    {
        $body = $input->body;
        $book = new Book(
            'bok_'.strtolower((string) Str::ulid()),
            $body->title,
            $body->subtitle === Missing::Value ? null : $body->subtitle,
            $body->isbn,
            $body->authors,
            $body->tags === Missing::Value ? [] : $body->tags,
            BookStatus::from(BookStatus::AVAILABLE),
            $body->publishedOn === Missing::Value ? null : $body->publishedOn,
            $body->labels === Missing::Value ? [] : $body->labels,
            1,
        );

        $this->books->insert($book, $context->tenant->id);
        $this->probe->reached('books.create');

        return CreateBookReply::created($book, '/v1/books/'.$book->id);
    }
}
