<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use LogicException;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Reply;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Routing\HandlerLocator;

/** The last step: it does not call `$next`. */
final class CallHandler implements Step
{
    public function __construct(private readonly HandlerLocator $handlers) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $interface = $exchange->endpoint->handler;
        $handler = $this->handlers->make($interface);
        $handle = [$handler, 'handle'];

        if (! $handler instanceof $interface || ! is_callable($handle)) {
            throw new LogicException("There is no handler that implements $interface.");
        }

        $exchange->handlerStarted = true;
        $reply = $handle($exchange->input(), $exchange->context());

        if (! $reply instanceof Reply) {
            throw new LogicException("The handler of {$exchange->endpoint->id} returned no reply.");
        }

        return $reply->answer();
    }
}
