<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Feature\Client;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\TestCase;
use Padosoft\OpenApi\Client\Connection;
use Padosoft\OpenApi\Tests\Feature\Client\Library\LibraryClient;

/** The generated client of the sample library against a faked server, on a clock that sleeping moves. */
abstract class ClientTestCase extends TestCase
{
    protected const BASE = 'https://api.example/v1';

    /** @var list<int> Milliseconds of every wait. */
    protected array $waits = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-27 10:00:00');
        Sleep::fake();
        Sleep::whenFakingSleep(function (CarbonInterval $duration): void {
            $this->waits[] = (int) $duration->totalMilliseconds;
            Carbon::setTestNow(Carbon::now()->add($duration));
        });
        Http::preventStrayRequests();
    }

    protected function connection(?Closure $token = null, ?Closure $refresh = null, ?Closure $onStepUp = null, float $timeout = 30): Connection
    {
        return new Connection(self::BASE, $token, $refresh, $onStepUp, timeout: $timeout);
    }

    protected function library(?Connection $connection = null): LibraryClient
    {
        return new LibraryClient($connection ?? $this->connection());
    }

    /** @return list<Request> */
    protected function sent(): array
    {
        $requests = [];

        foreach (Http::recorded() as [$request]) {
            $requests[] = $request;
        }

        return $requests;
    }

    /** The first value of a header, or an empty string. */
    protected static function header(Request $request, string $name): string
    {
        $value = $request->header($name)[0] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @return array<string, mixed> */
    protected static function book(string $id = 'bok_1'): array
    {
        return [
            'id' => $id, 'title' => 'Baudolino', 'subtitle' => null, 'isbn' => '9780306406157',
            'authors' => [['name' => 'Umberto Eco', 'born' => 1932]], 'tags' => [], 'status' => 'available',
            'published_on' => null, 'labels' => (object) [], 'revision' => 1,
        ];
    }

    /** @return array<string, mixed> */
    protected static function problem(string $code, int $status, mixed $details = null): array
    {
        return ['type' => "urn:problem:$code", 'title' => 'Problem', 'status' => $status, 'code' => $code]
            + ($details === null ? [] : ['details' => $details]);
    }

    /** @return array<string, mixed> */
    protected static function operation(string $status, ?int $percent = null, mixed $result = null, mixed $error = null): array
    {
        return [
            'object' => 'operation', 'id' => 'op_1', 'kind' => 'books.import', 'status' => $status,
            'progress' => ['percent' => $percent], 'cost' => null, 'result' => $result, 'error' => $error,
            'created_at' => '2026-12-27T10:00:00Z', 'finished_at' => null,
        ];
    }
}
