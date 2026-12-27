<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature;

use Closure;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\EndpointController;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Http\Steps\CheckScopes;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\GetBook\GetBookEndpoint;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\LendBook\LendBookEndpoint;
use Padosoft\OpenApi\Tests\TestCase;

final class RequestOrderTest extends TestCase
{
    public function test_steps_run_in_the_order_of_the_specification(): void
    {
        /** @var list<string> $log */
        $log = [];

        foreach (EndpointController::STEPS as $class) {
            $this->application()->bind($class, function () use ($class, &$log): Step {
                $real = $this->real($class);

                return new class($real, function (string $event) use (&$log): void {
                    $log[] = $event;
                }) implements Step
                {

                    /** @param Closure(string): void $record */
                    public function __construct(private readonly Step $real, private readonly Closure $record) {}

                    public function handle(Exchange $exchange, Closure $next): Answer
                    {
                        ($this->record)('in '.class_basename($this->real));
                        $answer = $this->real->handle($exchange, $next);
                        ($this->record)('out '.class_basename($this->real));

                        return $answer;
                    }
                };
            });
        }

        $this->api()->call(CreateBookEndpoint::class, body: self::newBook())->assertCreated();

        $this->assertSame([
            'in SignIn', 'in ResolveTenant', 'in CheckActorKind', 'in CheckScopes', 'in ValidateInput', 'in Idempotency', 'in CheckServerRules',
            'in AddHeaders', 'in ValidateAnswer', 'in LoadSubject', 'in ApplyPolicy', 'in CallHandler',
            'out CallHandler', 'out ApplyPolicy', 'out LoadSubject', 'out ValidateAnswer', 'out AddHeaders',
            'out CheckServerRules', 'out Idempotency', 'out ValidateInput', 'out CheckScopes', 'out CheckActorKind', 'out ResolveTenant', 'out SignIn',
        ], $log);
    }

    /** @param class-string $class */
    private function real(string $class): Step
    {
        $step = $this->application()->build($class);
        $this->assertInstanceOf(Step::class, $step);

        return $step;
    }

    public function test_a_step_can_be_replaced_in_the_container(): void
    {
        $this->application()->bind(CheckScopes::class, fn (): Step => new class implements Step
        {
            public function handle(Exchange $exchange, Closure $next): Answer
            {
                return $next($exchange);
            }
        });
        $this->book();

        $this->api(self::person(scopes: []))->call(GetBookEndpoint::class, ['book_id' => 'bok_1'])->assertOk();
    }

    public function test_the_earlier_failure_wins(): void
    {
        $this->api()->actingAs(null)->call(CreateBookEndpoint::class, body: ['title' => 5])
            ->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer')->assertJsonPath('code', 'unauthorized');

        $this->api(self::person(scopes: []))->call(CreateBookEndpoint::class, body: ['title' => 5])
            ->assertForbidden()->assertJsonPath('details.missing_scopes', ['books:write'])
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="books:write"');

        // Validation comes before the key, the key before the subject.
        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_none'], body: ['days' => 1], idempotencyKey: false)
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_none'], body: ['member_id' => 'm', 'days' => 1], idempotencyKey: false)
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->api()->call(LendBookEndpoint::class, ['book_id' => 'bok_none'], body: ['member_id' => 'm', 'days' => 1])
            ->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->api()->call(EditBookEndpoint::class, ['book_id' => 'bok_none'], body: ['title' => 'x'])
            ->assertNotFound();
    }
}
