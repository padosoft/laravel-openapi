<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library\Http\Books;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Padosoft\OpenApi\Data\Missing;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\Errors\BookAlreadyLent;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\Errors\BookAlreadyLentDetails;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookReply;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Schemas\Loan;
use Padosoft\OpenApi\Tests\Fixtures\Library\Books;
use Padosoft\OpenApi\Tests\Fixtures\Library\Probe;

final class LendBook implements LendBookHandler
{
    public function __construct(private readonly Books $books, private readonly Probe $probe) {}

    public function handle(LendBookInput $input, RequestContext $context): LendBookReply
    {
        $due = '2027-01-10';
        $loan = new Loan(
            'lon_'.strtolower((string) Str::ulid()),
            $input->params->bookId,
            $input->body->memberId,
            $due,
            $input->body->note === Missing::Value ? null : $input->body->note,
        );
        DB::table('loans')->insert([
            'id' => $loan->id, 'book_id' => $loan->bookId, 'member_id' => $loan->memberId, 'due_on' => $loan->dueOn, 'note' => $loan->note,
        ]);
        $this->probe->reached('books.lend');

        // Written first on purpose: the loan above must be undone when the book turns out to be lent.
        if ($this->books->query()->where('id', $loan->bookId)->where('status', 'available')->update(['status' => 'lent']) !== 1) {
            throw new BookAlreadyLent(new BookAlreadyLentDetails($due));
        }

        return LendBookReply::created($loan);
    }
}
