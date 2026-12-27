<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use DateTimeImmutable;
use Padosoft\OpenApi\Data\Serializer;
use Padosoft\OpenApi\Operations\Operation;
use Padosoft\OpenApi\Operations\OperationStatus;
use Padosoft\OpenApi\Operations\Progress;
use PHPUnit\Framework\TestCase;

/** The body of an operation is `OperationBody` of `@padosoft/openapi`, in every API. */
final class OperationTest extends TestCase
{
    public function test_what_is_unknown_is_left_out_of_the_progress_except_the_percent(): void
    {
        $this->assertSame(
            '{"object":"operation","id":"op_1","kind":"video.render","status":"queued","progress":{"percent":null},"cost":null,"result":null,"error":null,"created_at":"2026-12-27T10:00:00Z","finished_at":null}',
            $this->wire(null),
        );
        $this->assertStringContainsString('"progress":{"percent":null},', $this->wire(new Progress));
        $this->assertStringContainsString('"progress":{"percent":12.5,"stage":"cut"},', $this->wire(new Progress('cut', 12.5)));
        $this->assertStringContainsString('"progress":{"percent":null,"message":"Waiting"},', $this->wire(new Progress(message: 'Waiting')));
    }

    public function test_the_problem_of_a_failure_has_a_detail(): void
    {
        $this->assertStringContainsString('"error":{"title":"It broke","detail":"It broke"}', $this->wire(null, ['title' => 'It broke']));
        $this->assertStringContainsString('"error":{"title":"It broke","detail":"Why"}', $this->wire(null, ['title' => 'It broke', 'detail' => 'Why']));
    }

    /** @param array<string, mixed>|null $error */
    private function wire(?Progress $progress, ?array $error = null): string
    {
        $operation = new Operation('op_1', 'video.render', OperationStatus::Queued, '/operations/op_1', new DateTimeImmutable('2026-12-27T11:00:00+01:00'), $progress, error: $error);

        return (string) json_encode($operation->toWire(new Serializer));
    }
}
