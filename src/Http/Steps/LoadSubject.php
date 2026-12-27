<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Padosoft\OpenApi\Concurrency\EntityTag;
use Padosoft\OpenApi\Concurrency\IfMatch;
use Padosoft\OpenApi\Contracts\SubjectResolver;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Problems\Problems;

/** Finds the record the endpoint acts on, and checks `If-Match` against it early. */
final class LoadSubject implements Step
{
    public function __construct(private readonly Repository $config, private readonly Container $container) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $reference = $exchange->endpoint->subject;

        if ($reference !== null) {
            $class = $this->config->get("openapi.subjects.{$reference->kind}");
            $resolver = is_string($class) ? $this->container->make($class) : null;

            if (! $resolver instanceof SubjectResolver) {
                throw new LogicException("openapi.subjects has no resolver for {$reference->kind}.");
            }

            $id = $exchange->wire()->params->{$reference->parameter} ?? null;

            if (! is_string($id) && ! is_int($id)) {
                throw new LogicException("The parameter {$reference->parameter} holds no id.");
            }

            $exchange->subject = $resolver->resolve((string) $id, $exchange->actor(), $exchange->tenant())
                ?? throw Problems::notFound();
        }

        if ($exchange->endpoint->ifMatch) {
            $this->checkIfMatch($exchange);
        }

        return $next($exchange);
    }

    private function checkIfMatch(Exchange $exchange): void
    {
        $lines = array_filter($exchange->request->headers->all('if-match'), is_string(...));

        if ($lines === []) {
            throw Problems::preconditionRequired();
        }

        $exchange->ifMatch = IfMatch::parse(implode(', ', $lines)) ?? throw Problems::validation([
            new Issue('/headers/If-Match', 'invalid_format', 'Send the quoted value of ETag.'),
        ]);

        $revision = $exchange->subject?->revision;

        if ($revision === null) {
            throw new LogicException("{$exchange->endpoint->id} needs a subject with a revision for If-Match.");
        }

        if (! $exchange->ifMatch->matches(EntityTag::fromRevision($revision))) {
            throw Problems::preconditionFailed($revision);
        }
    }
}
