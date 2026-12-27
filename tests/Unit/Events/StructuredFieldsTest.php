<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Events;

use Padosoft\OpenApi\Events\StructuredFields\ByteSequence;
use Padosoft\OpenApi\Events\StructuredFields\Date;
use Padosoft\OpenApi\Events\StructuredFields\DisplayString;
use Padosoft\OpenApi\Events\StructuredFields\InnerList;
use Padosoft\OpenApi\Events\StructuredFields\Item;
use Padosoft\OpenApi\Events\StructuredFields\MalformedField;
use Padosoft\OpenApi\Events\StructuredFields\Parser;
use Padosoft\OpenApi\Events\StructuredFields\Serializer;
use Padosoft\OpenApi\Events\StructuredFields\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StructuredFieldsTest extends TestCase
{
    public function test_it_reads_every_type_and_writes_it_back(): void
    {
        $field = 'a=1, b=-2.5, c="x \\"y\\" \\\\", d=tok/en:1, e=:aGVsbG8=:, f=?0, g, h=@1659578233, i=%"f%c3%bc", j=(1 "2";p);q=9';
        $members = Parser::dictionary($field);

        self::assertEquals(new Item(1), $members['a']);
        self::assertEquals(new Item(-2.5), $members['b']);
        self::assertEquals(new Item('x "y" \\'), $members['c']);
        self::assertEquals(new Item(new Token('tok/en:1')), $members['d']);
        self::assertEquals(new Item(new ByteSequence('hello')), $members['e']);
        self::assertEquals(new Item(false), $members['f']);
        self::assertEquals(new Item(true), $members['g']);
        self::assertEquals(new Item(new Date(1659578233)), $members['h']);
        self::assertEquals(new Item(new DisplayString('fü')), $members['i']);
        self::assertEquals(new InnerList([new Item(1), new Item('2', ['p' => true])], ['q' => 9]), $members['j']);
        self::assertSame($field, Serializer::dictionary($members));
    }

    public function test_whitespace_duplicates_and_lists(): void
    {
        self::assertEquals(['a' => new Item(2)], Parser::dictionary("  a=1 \t,\ta=2  "));
        self::assertCount(3, Parser::list('1, (2 3), x'));
        self::assertEquals(new Item(1.0), Parser::item('1.0'));
        self::assertSame('1.0', Serializer::item(new Item(1.0)));
        self::assertSame([], Parser::dictionary(''));
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        $bad = [
            'a=1,', 'a=1 b=2', 'A=1', 'a="x', 'a="\\n"', "a=\"\t\"", 'a=:###:', 'a=:abc', 'a=?2', 'a=1.', 'a=1.2345',
            'a=1234567890123456', 'a=(1 2', 'a=(1,2)', 'a=@1.5', 'a=%"%C3"', 'a=%"%c3"', 'a=é', "a=1\n",
        ];

        foreach ($bad as $input) {
            yield $input => [$input];
        }
    }

    #[DataProvider('malformed')]
    public function test_it_refuses_malformed_fields(string $input): void
    {
        $this->expectException(MalformedField::class);
        Parser::dictionary($input);
    }
}
