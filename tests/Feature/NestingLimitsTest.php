<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Padosoft\OpenApi\Http\PublicRequestContext;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Tests\Fixtures\Extra\ExtraApi;
use Padosoft\OpenApi\Tests\Fixtures\Extra\NothingHandler;
use Padosoft\OpenApi\Tests\Fixtures\Extra\NothingInput;
use Padosoft\OpenApi\Tests\Fixtures\Extra\NothingReply;
use Padosoft\OpenApi\Tests\Fixtures\Extra\TreeEndpoint;
use Padosoft\OpenApi\Tests\TestCase;
use Padosoft\OpenApi\Validation\ComplexityGuard;
use Padosoft\OpenApi\Validation\SchemaPruner;
use Symfony\Component\HttpFoundation\Response;

/** Small requests must not cost a lot of time or memory. The endpoint is public. */
final class NestingLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::prefix('extra')->group(fn () => ApiRoutes::add(TreeEndpoint::class));
        $this->application()->bind(NothingHandler::class, fn () => new class implements NothingHandler
        {
            public function handle(NothingInput $input, PublicRequestContext $context): NothingReply
            {
                return new NothingReply;
            }
        });
    }

    public function test_a_recursive_union_is_accepted_while_it_stays_cheap(): void
    {
        $this->send('{"node":'.self::chain(8).'}')->assertNoContent();
        $this->send('{"node":'.self::chain(8, '"zz":1').'}')->assertStatus(422);
    }

    public function test_a_recursive_union_that_would_grow_without_end_is_refused_at_once(): void
    {
        foreach ([self::chain(30), self::chain(30, '"zz":1'), self::chain(60)] as $node) {
            $started = hrtime(true);
            $response = $this->send('{"node":'.$node.'}');

            $response->assertStatus(422)->assertJsonPath('code', 'validation_failed');
            $this->assertSame(['/body' => 'too_complex'], $this->issues($response));
            $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
        }
    }

    public function test_the_nesting_of_a_body_has_a_limit(): void
    {
        $this->send(self::nested(64))->assertNoContent();

        $response = $this->send(self::nested(65));
        $response->assertStatus(422);
        $this->assertSame(['/body' => 'too_deep'], $this->issues($response));

        // Far deeper, and invalid at the bottom: this used to use all the memory.
        $this->send(self::nested(5000, '{"zz":1}'))->assertStatus(422);

        config(['openapi.max_body_depth' => 3]);
        $this->send(self::nested(4))->assertStatus(422);
    }

    public function test_the_limits_do_not_count_what_cannot_grow(): void
    {
        $api = ApiRoutes::api(ExtraApi::class);
        $guard = $this->application()->make(ComplexityGuard::class);
        // Both branches go into `child`, so it is checked twice.
        $wide = json_decode('{"node":{"child":{}}}');

        $this->assertFalse($guard->tooComplex($api, 'Tree.json', $wide, 2));
        $this->assertTrue($guard->tooComplex($api, 'Tree.json', $wide, 1));
    }

    public function test_a_large_document_of_tagged_blocks_is_an_ordinary_one(): void
    {
        $this->send('{"blocks":['.self::blocks(5000).']}')->assertNoContent();

        $response = $this->send('{"blocks":['.self::blocks(4999).',{"kind":"paragraph","text":5}]}');
        $response->assertStatus(422);
        $this->assertSame(['/body/blocks/1250/text' => 'invalid_type'], $this->issues($response));
    }

    public function test_tagged_blocks_may_nest_as_deep_as_any_value(): void
    {
        // Each block is an object and a list: 31 groups and the paragraph make 64 with the root.
        $nested = fn (int $groups): string => '{"blocks":['.str_repeat('{"kind":"group","children":[', $groups).'{"kind":"paragraph","text":"x"}'.str_repeat(']}', $groups).']}';

        $this->send($nested(30))->assertNoContent();
        $this->send($nested(31))->assertStatus(422);
    }

    public function test_a_wrong_or_missing_tag_is_one_issue_that_names_the_choices(): void
    {
        $wrong = $this->send('{"blocks":[{"kind":"table","rows":[1]}]}');
        $this->assertSame(['/body/blocks/0/kind' => 'invalid_value'], $this->issues($wrong));
        $this->assertStringContainsString('paragraph, group', $this->message($wrong));

        $missing = $this->send('{"blocks":[{"text":"x"}]}');
        $this->assertSame(['/body/blocks/0/kind' => 'required'], $this->issues($missing));
        $this->assertStringContainsString('paragraph, group', $this->message($missing));

        $this->assertSame(['/body/blocks/0' => 'invalid_type'], $this->issues($this->send('{"blocks":[7]}')));
        $this->assertSame(['/body/blocks/0/text' => 'required'], $this->issues($this->send('{"blocks":[{"kind":"paragraph"}]}')));
    }

    public function test_a_reference_beside_properties_is_counted_too(): void
    {
        $api = ApiRoutes::api(ExtraApi::class);
        $guard = $this->application()->make(ComplexityGuard::class);

        $this->assertTrue($guard->tooComplex($api, 'Both.json', json_decode(self::nested(30)), 4096));
        $this->assertFalse($guard->tooComplex($api, 'Both.json', json_decode(self::nested(5)), 4096));
    }

    public function test_the_pruner_does_not_walk_a_union_twice_at_every_level(): void
    {
        $api = ApiRoutes::api(ExtraApi::class);
        $value = json_decode('{"node":'.str_repeat('{"child":', 40).'{"extra":1}'.str_repeat('}', 40).'}');
        $started = hrtime(true);

        $this->application()->make(SchemaPruner::class)->prune($api, 'Tree.json', $value);

        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    /** @return TestResponse<Response> */
    private function send(string $body): TestResponse
    {
        return $this->raw('POST', '/extra/tree', $body);
    }

    private static function chain(int $depth, string $bottom = '"kind":"b"'): string
    {
        return str_repeat('{"kind":"b","child":', $depth - 1).'{'.($bottom === '"kind":"b"' ? $bottom : '"kind":"b",'.$bottom).'}'.str_repeat('}', $depth - 1);
    }

    /** @param TestResponse<Response> $response */
    private function message(TestResponse $response): string
    {
        $message = $response->json('issues.0.message');
        $this->assertIsString($message);

        return $message;
    }

    /** Paragraphs in groups of three: `$count` blocks in all, the groups included. */
    private static function blocks(int $count): string
    {
        $groups = [];

        while ($count > 0) {
            $inside = min($count - 1, 3);
            $groups[] = '{"kind":"group","children":['.implode(',', array_fill(0, $inside, '{"kind":"paragraph","text":"x"}')).']}';
            $count -= $inside + 1;
        }

        return implode(',', $groups);
    }

    private static function nested(int $depth, string $bottom = '{}'): string
    {
        return str_repeat('{"next":', $depth - 1).$bottom.str_repeat('}', $depth - 1);
    }
}
