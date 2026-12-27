<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Library;

use Closure;

/** Lets a test step into a handler, and counts handler runs. Bound as an instance for each test. */
final class Probe
{
    /** @var array<string, int> */
    public array $runs = [];

    /** @var (Closure(string): void)|null */
    public ?Closure $hook = null;

    public function reached(string $point): void
    {
        $this->runs[$point] = ($this->runs[$point] ?? 0) + 1;

        if ($this->hook !== null) {
            ($this->hook)($point);
        }
    }
}
