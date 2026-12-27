<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Author;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Book;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\BookStatus;

/** The sample application's book storage. */
final class Books
{
    public function query(): Builder
    {
        return DB::table('books');
    }

    public function insert(Book $book, string $tenant = 'default'): void
    {
        $this->query()->insert(['id' => $book->id, 'tenant' => $tenant, ...$this->row($book)]);
    }

    public function find(string $id, string $tenant = 'default'): ?Book
    {
        $row = $this->query()->where('id', $id)->where('tenant', $tenant)->first();

        return $row === null ? null : $this->book($row);
    }

    /** False when the record changed since that revision. */
    public function update(Book $book, int $revision): bool
    {
        return $this->query()->where('id', $book->id)->where('revision', $revision)->update($this->row($book)) === 1;
    }

    public function book(object $row): Book
    {
        /** @var array{id: string, title: string, subtitle: ?string, isbn: string, authors: string, tags: string, status: string, published_on: ?string, labels: string, revision: int|string} $data */
        $data = (array) $row;
        /** @var list<array{name: string, born: ?int}> $authors */
        $authors = json_decode($data['authors'], true);
        /** @var list<string> $tags */
        $tags = json_decode($data['tags'], true);
        /** @var array<string, string> $labels */
        $labels = json_decode($data['labels'], true);

        return new Book(
            $data['id'],
            $data['title'],
            $data['subtitle'],
            $data['isbn'],
            array_map(fn (array $author): Author => new Author($author['name'], $author['born']), $authors),
            $tags,
            BookStatus::from($data['status']),
            $data['published_on'],
            $labels,
            (int) $data['revision'],
        );
    }

    /** @return array<string, int|string|null> */
    private function row(Book $book): array
    {
        return [
            'title' => $book->title,
            'subtitle' => $book->subtitle,
            'isbn' => $book->isbn,
            'authors' => (string) json_encode(array_map(fn (Author $author): array => ['name' => $author->name, 'born' => $author->born], $book->authors)),
            'tags' => (string) json_encode($book->tags),
            'status' => $book->status->value,
            'published_on' => $book->publishedOn,
            'labels' => (string) json_encode((object) $book->labels),
            'revision' => $book->revision,
        ];
    }
}
