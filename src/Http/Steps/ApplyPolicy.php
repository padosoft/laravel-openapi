<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Illuminate\Contracts\Container\Container;
use Padosoft\OpenApi\Contracts\ActionPolicy;
use Padosoft\OpenApi\Contracts\ProposalGateway;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Policy\Action;
use Padosoft\OpenApi\Policy\DescribeTemplate;
use Padosoft\OpenApi\Policy\PolicyDecision;
use Padosoft\OpenApi\Policy\ProposalRequest;
use Padosoft\OpenApi\Policy\Risk;
use Padosoft\OpenApi\Policy\Verdict;
use Padosoft\OpenApi\Problems\Problems;
use Psr\Log\LoggerInterface;

/** Allow, deny, or answer 202 with a proposal and leave the handler alone. */
final class ApplyPolicy implements Step
{
    public function __construct(
        private readonly ActionPolicy $policy,
        private readonly DescribeTemplate $describe,
        private readonly Container $container,
        private readonly LoggerInterface $log,
    ) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        // Anyone may call a public endpoint, and leaving out the credentials would get around a refusal.
        if ($exchange->isPublic()) {
            return $next($exchange);
        }

        $endpoint = $exchange->endpoint;
        $action = new Action(
            $endpoint->id,
            $endpoint->effect(),
            $exchange->tenant(),
            $exchange->subject,
            $exchange->subject->risk ?? Risk::Low,
        );
        $decision = $this->policy->decide($exchange->actor(), $action);

        return match ($decision->verdict) {
            Verdict::Allow => $next($exchange),
            Verdict::Deny => throw Problems::forbidden(),
            Verdict::AskPerson => $this->propose($exchange, $action, $decision),
        };
    }

    private function propose(Exchange $exchange, Action $action, PolicyDecision $decision): Answer
    {
        if (! $this->container->bound(ProposalGateway::class)) {
            // Without a place to keep the proposal the action cannot wait, so it is refused.
            $this->log->error("The policy asks for a person on {$action->name}, but no ProposalGateway is bound.");

            throw Problems::forbidden('This action needs the approval of a person, which is not available.');
        }

        $input = $exchange->wire();
        $template = $exchange->endpoint->agent->describe;

        $proposal = $this->container->make(ProposalGateway::class)->propose(new ProposalRequest(
            $exchange->actor(),
            $exchange->tenant(),
            $action,
            $decision,
            $template === null ? $action->name : $this->describe->fill($template, $input),
            $input,
            $exchange->request->headers->get('If-Match'),
            $exchange->idempotencyKey,
            $exchange->requestId,
        ));

        return Answer::proposal(
            (object) (['object' => 'proposal', 'id' => $proposal->id] + $proposal->body),
            ['Location' => $proposal->location],
        );
    }
}
