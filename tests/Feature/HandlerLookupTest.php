<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Padosoft\OpenApi\Http\RequestContext;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Routing\HandlerLocator;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookHandler;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookInput;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookReply;
use Padosoft\OpenApi\Tests\TestCase;

final class HandlerLookupTest extends TestCase
{
    private const GENERATED = 'Padosoft\\OpenApi\\Tests\\Fixtures\\Generated';

    private const HANDLERS = 'Padosoft\\OpenApi\\Tests\\Fixtures\\Library\\Http';

    public function test_the_class_is_found_by_the_namespace_of_the_interface(): void
    {
        $this->assertSame(self::HANDLERS.'\\Books\\GetBook', $this->application()->make(HandlerLocator::class)->classFor(GetBookHandler::class));
        $this->assertFalse($this->application()->bound(GetBookHandler::class));

        $this->book();
        $this->api()->call(GetBookEndpoint::class, params: ['book_id' => 'bok_1'])->assertOk();
    }

    public function test_the_longest_configured_namespace_wins_and_only_whole_names_count(): void
    {
        config(['openapi.handlers' => [
            'App\\Api' => 'App\\Http\\Api',
            'App\\Api\\Admin\\' => '\\App\\Admin\\',
        ]]);
        $locator = $this->application()->make(HandlerLocator::class);

        $this->assertSame('App\\Http\\Api\\Books\\EditBook', $locator->classFor('App\\Api\\Books\\EditBook\\EditBookHandler'));
        $this->assertSame('App\\Admin\\Users\\Ban', $locator->classFor('App\\Api\\Admin\\Users\\Ban\\BanHandler'));
        $this->assertNull($locator->classFor('App\\Apis\\Books\\EditBook\\EditBookHandler'));
    }

    public function test_an_explicit_binding_wins(): void
    {
        $this->application()->bind(GetBookHandler::class, fn () => new class implements GetBookHandler
        {
            public function handle(GetBookInput $input, RequestContext $context): GetBookReply
            {
                throw Problems::conflict();
            }
        });
        $this->book();

        $this->api()->call(GetBookEndpoint::class, params: ['book_id' => 'bok_1'])->assertStatus(409);
    }

    public function test_check_says_which_class_it_expected(): void
    {
        $this->api();
        config(['openapi.handlers' => [self::GENERATED => 'App\\Nowhere']]);
        $this->assertStringContainsString('App\\\\Nowhere\\\\Books\\\\GetBook', $this->check());

        config(['openapi.handlers' => []]);
        $this->assertStringContainsString('openapi.handlers', $this->check());
    }

    private function check(): string
    {
        $this->assertSame(1, Artisan::call('openapi:check', ['--json' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('handler_not_found', $output);

        return $output;
    }
}
