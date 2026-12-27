<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use InvalidArgumentException;
use Padosoft\OpenApi\Concurrency\EntityTag;
use Padosoft\OpenApi\Concurrency\IfMatch;
use Padosoft\OpenApi\Concurrency\MergePatch;
use Padosoft\OpenApi\Idempotency\Fingerprint;
use Padosoft\OpenApi\Idempotency\KeyHeader;
use Padosoft\OpenApi\Pagination\CursorCodec;
use Padosoft\OpenApi\Pagination\CursorError;
use Padosoft\OpenApi\Policy\Proposal;
use Padosoft\OpenApi\Validation\QueryString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpRulesTest extends TestCase
{
    /** @return list<array{string, string, string}> The test cases of RFC 7396, appendix A. */
    public static function mergePatches(): array
    {
        return [
            ['{"a":"b"}', '{"a":"c"}', '{"a":"c"}'],
            ['{"a":"b"}', '{"b":"c"}', '{"a":"b","b":"c"}'],
            ['{"a":"b"}', '{"a":null}', '{}'],
            ['{"a":"b","b":"c"}', '{"a":null}', '{"b":"c"}'],
            ['{"a":["b"]}', '{"a":"c"}', '{"a":"c"}'],
            ['{"a":"c"}', '{"a":["b"]}', '{"a":["b"]}'],
            ['{"a":{"b":"c"}}', '{"a":{"b":"d","c":null}}', '{"a":{"b":"d"}}'],
            ['{"a":[{"b":"c"}]}', '{"a":[1]}', '{"a":[1]}'],
            ['["a","b"]', '["c","d"]', '["c","d"]'],
            ['{"a":"b"}', '["c"]', '["c"]'],
            ['{"a":"foo"}', 'null', 'null'],
            ['{"a":"foo"}', '"bar"', '"bar"'],
            ['{"e":null}', '{"a":1}', '{"e":null,"a":1}'],
            ['[1,2]', '{"a":"b","c":null}', '{"a":"b"}'],
            ['{}', '{"a":{"bb":{"ccc":null}}}', '{"a":{"bb":{}}}'],
        ];
    }

    #[DataProvider('mergePatches')]
    public function test_merge_patch(string $target, string $patch, string $result): void
    {
        $original = json_decode($target);
        $merged = MergePatch::apply($original, json_decode($patch));

        $this->assertSame($result, json_encode($merged));
        $this->assertSame($target, json_encode($original), 'The target was changed.');
    }

    public function test_entity_tags(): void
    {
        $this->assertSame('"r7"', EntityTag::fromRevision(7));
        $this->assertTrue(IfMatch::parse('"r6", "r7"')?->matches('"r7"'));
        $this->assertTrue(IfMatch::parse('*')?->matches('"r7"'));
        $this->assertFalse(IfMatch::parse('W/"r7"')?->matches('"r7"'));
        // A comma is allowed inside a tag.
        $this->assertFalse(IfMatch::parse('"r7,r8"')?->matches('"r7"'));
        $this->assertNull(IfMatch::parse('r7'));
        $this->assertNull(IfMatch::parse(''));
        $this->assertNull(IfMatch::parse('"r7" "r8"'));

        $this->expectException(InvalidArgumentException::class);
        EntityTag::fromRevision('a"b');
    }

    public function test_idempotency_keys(): void
    {
        $this->assertSame('abc', KeyHeader::parse('"abc"'));
        $this->assertSame('abc', KeyHeader::parse('abc'));
        $this->assertSame('a "b" \\', KeyHeader::parse('"a \\"b\\" \\\\"'));
        $this->assertNull(KeyHeader::parse('"a\\n"'));
        $this->assertNull(KeyHeader::parse("\"abc\"\n"));
        $this->assertNull(KeyHeader::parse('a b'));
        $this->assertNull(KeyHeader::parse('é'));
    }

    public function test_the_fingerprint_ignores_the_order_of_members_only(): void
    {
        $of = fn (string $json): string => Fingerprint::of(json_decode($json));

        $this->assertSame($of('{"a":1,"b":{"c":2,"d":3}}'), $of('{"b":{"d":3,"c":2},"a":1}'));
        $this->assertNotSame($of('{"a":[1,2]}'), $of('{"a":[2,1]}'));
        $this->assertNotSame($of('{"a":{}}'), $of('{"a":[]}'));
        $this->assertNotSame($of('{"a":null}'), $of('{}'));
        $this->assertNotSame($of('{"a":1}'), $of('{"a":"1"}'));
    }

    public function test_cursors_are_signed_and_bound_and_survive_a_change_of_key(): void
    {
        $old = new CursorCodec(['old-key']);
        $new = new CursorCodec(['new-key', 'old-key']);
        $cursor = $old->encode(['at' => 1.0, 'id' => 'x'], 'list', 'filters');

        $this->assertSame(['at' => 1.0, 'id' => 'x'], $new->decode($cursor, 'list', 'filters'));
        $this->assertSame(CursorError::Invalid, (new CursorCodec(['new-key']))->decode($cursor, 'list', 'filters'));
        $this->assertSame(CursorError::Invalid, $old->decode($cursor, 'other', 'filters'));
        $this->assertSame(CursorError::Invalid, $old->decode($cursor, 'other', 'other'));
        $this->assertSame(CursorError::FiltersChanged, $old->decode($cursor, 'list', 'other'));
        $this->assertSame(CursorError::Invalid, $old->decode('x.y.z', 'list', 'filters'));
    }

    public function test_a_proposal_says_where_the_decision_can_be_read(): void
    {
        $this->assertSame('/proposals/1', (new Proposal('1', '/proposals/1'))->location);

        $this->expectException(InvalidArgumentException::class);
        new Proposal('1', '');
    }

    public function test_query_strings(): void
    {
        $this->assertSame(['a' => ['1', '2'], 'b c' => ['d e'], 'f' => [''], 'g[]' => ['h=i']], QueryString::parse('a=1&a=2&b+c=d%20e&f&g[]=h=i&'));
    }
}
