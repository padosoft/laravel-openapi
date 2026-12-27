<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use LogicException;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Routing\HandlerLocator;

/**
 * Rules that JSON Schema cannot express are methods of the handler. They run after the idempotency
 * key is looked up, so that a repeat of a request that worked is not judged again, and what they
 * refuse is not remembered.
 */
final class CheckServerRules implements Step
{
    public function __construct(private readonly HandlerLocator $handlers) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $endpoint = $exchange->endpoint;

        if ($endpoint->serverRules === []) {
            return $next($exchange);
        }

        $handler = $this->handlers->make($endpoint->handler);
        $issues = [];

        foreach ($endpoint->serverRules as $rule => $method) {
            $check = [$handler, $method];

            if (! is_callable($check)) {
                throw new LogicException("The handler of {$endpoint->id} does not implement the rule $rule.");
            }

            $found = $check($exchange->input(), $exchange->context());

            foreach (is_array($found) ? $found : [] as $issue) {
                if ($issue instanceof Issue) {
                    $issues[] = $issue;
                }
            }
        }

        if ($issues !== []) {
            throw Problems::validation($issues);
        }

        return $next($exchange);
    }
}
