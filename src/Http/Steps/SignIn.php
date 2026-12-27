<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use LogicException;
use Padosoft\OpenApi\Contracts\ActorResolver;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Problems\ExceptionMapper;
use Padosoft\OpenApi\Problems\Problems;

final class SignIn implements Step
{
    public function __construct(private readonly ActorResolver $actors, private readonly ExceptionMapper $mapper) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $violations = $exchange->endpoint->accessViolations();

        if ($violations !== []) {
            throw new LogicException("{$exchange->endpoint->id} is public and declares ".implode(', ', $violations).'.');
        }

        $exchange->actor = $this->actors->resolve($exchange->request);

        if ($exchange->actor === null && ! $exchange->isPublic()) {
            throw Problems::unauthorized($this->mapper->challenge());
        }

        return $next($exchange);
    }
}
