<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Testing;

use Padosoft\OpenApi\Events\CloudEvent;
use Padosoft\OpenApi\Events\EventReader;
use Padosoft\OpenApi\Events\Security\Target;
use Padosoft\OpenApi\Events\Signature\EventVerifier;
use Padosoft\OpenApi\Events\Signature\SignedRequest;
use Padosoft\OpenApi\Events\Transport\TransportFailure;
use Padosoft\OpenApi\Events\Transport\TransportResult;
use Padosoft\OpenApi\Events\Transport\WebhookTransport;

/**
 * Stands in for every customer endpoint: bind it as WebhookTransport. Nothing leaves the
 * process. With a verifier it also checks each signature, as a real receiver would.
 */
final class FakeReceiver implements WebhookTransport
{
    /** @var list<SignedRequest> */
    private array $requests = [];

    /** @var list<TransportResult|TransportFailure> */
    private array $queue = [];

    public function __construct(private readonly ?EventVerifier $verifier = null) {}

    /** Queues answers, used in order; after them every answer is 204. */
    public function answer(TransportResult|TransportFailure ...$answers): self
    {
        array_push($this->queue, ...array_values($answers));

        return $this;
    }

    public function send(string $method, Target $target, array $headers, string $body, int $maxResponseBytes): TransportResult
    {
        $request = new SignedRequest($method, $target->url, $headers, $body);
        $this->verifier?->verify($request);
        $this->requests[] = $request;

        $answer = array_shift($this->queue) ?? new TransportResult(204);

        return $answer instanceof TransportFailure ? throw $answer : $answer;
    }

    /** @return list<SignedRequest> */
    public function requests(): array
    {
        return $this->requests;
    }

    /** @return list<CloudEvent> */
    public function events(): array
    {
        return array_map(static fn (SignedRequest $r): CloudEvent => EventReader::single($r->body), $this->requests);
    }
}
