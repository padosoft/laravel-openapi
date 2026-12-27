<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Padosoft\OpenApi\Data\Serializer;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\InvalidAnswer;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Operations\Operation;
use Padosoft\OpenApi\Validation\IssueMapper;
use Padosoft\OpenApi\Validation\SchemaPruner;
use Padosoft\OpenApi\Validation\SchemaStore;
use Psr\Log\LoggerInterface;

/**
 * Acts on the way back. Undeclared fields are always removed. A wrong answer is an error outside
 * production; in production it is logged, and only a sample of the answers is checked.
 */
final class ValidateAnswer implements Step
{
    public function __construct(
        private readonly Serializer $serializer,
        private readonly SchemaStore $schemas,
        private readonly SchemaPruner $pruner,
        private readonly IssueMapper $issues,
        private readonly Repository $config,
        private readonly Application $app,
        private readonly LoggerInterface $log,
    ) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $answer = $next($exchange);
        $endpoint = $exchange->endpoint;
        $api = $exchange->api;

        $body = $answer->body instanceof Operation
            ? $answer->body->toWire($this->serializer)
            : $this->serializer->toWire($answer->body);

        if (! $answer->proposal && ! array_key_exists($answer->status, $endpoint->responses)) {
            $this->report($exchange, "status {$answer->status} is not declared");

            return $answer->withBody($body);
        }

        $schema = $answer->proposal ? $endpoint->proposalSchema : ($endpoint->responses[$answer->status] ?? null);

        if ($schema === null) {
            if ($body !== null && ! $answer->proposal) {
                $this->report($exchange, "status {$answer->status} has no body");

                return $answer->withBody(null);
            }

            return $answer->withBody($body);
        }

        $body = $this->pruner->prune($api, $schema, $body);

        if ($this->mode() !== 'sample' || $this->sampled()) {
            $error = $this->mode() === 'off' ? null : $this->schemas->validate($api, $schema, $body);

            if ($error !== null) {
                $pointers = array_map(
                    fn ($issue): string => $issue->pointer.' '.$issue->code,
                    $this->issues->issues($error, ''),
                );
                $this->report($exchange, "status {$answer->status} does not match $schema: ".implode(', ', $pointers));
            }
        }

        return $answer->withBody($body);
    }

    private function mode(): string
    {
        $mode = $this->config->get('openapi.responses.validate');

        if (is_string($mode)) {
            return $mode;
        }

        return $this->app->environment('production') ? 'sample' : 'strict';
    }

    private function sampled(): bool
    {
        $rate = $this->config->get('openapi.responses.sample_rate');

        return random_int(1, 1_000_000) <= (is_numeric($rate) ? (float) $rate : 0.01) * 1_000_000;
    }

    private function report(Exchange $exchange, string $problem): void
    {
        $message = "Wrong answer of {$exchange->endpoint->id}: $problem.";

        if ($this->mode() === 'strict') {
            throw new InvalidAnswer($message);
        }

        $this->log->error($message, ['request_id' => $exchange->requestId]);
    }
}
