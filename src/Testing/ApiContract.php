<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Testing;

use Padosoft\OpenApi\Definition\Endpoint;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Padosoft\OpenApi\Validation\IssueMapper;
use Padosoft\OpenApi\Validation\SchemaStore;
use Symfony\Component\HttpFoundation\Response;

/** Compares a response with the definition of its endpoint. */
final class ApiContract
{
    public function __construct(private readonly SchemaStore $schemas, private readonly IssueMapper $issues) {}

    /** @return list<string> */
    public function failures(Endpoint $endpoint, Response $response): array
    {
        $api = ApiRoutes::api($endpoint->api);
        $status = $response->getStatusCode();
        $content = (string) $response->getContent();
        $type = (string) $response->headers->get('Content-Type');
        $failures = [];

        if (! $response->headers->has('X-Request-Id')) {
            $failures[] = 'X-Request-Id is missing.';
        }

        if ($endpoint->deprecation !== null && ! $response->headers->has('Deprecation')) {
            $failures[] = 'Deprecation is missing.';
        }

        $etag = $response->headers->get('ETag');

        if ($etag !== null && preg_match('/^"[^"]+"$/', $etag) !== 1) {
            $failures[] = 'ETag is not a strong entity tag.';
        }

        if ($status >= 400) {
            $problem = json_decode($content, true);

            if (! str_starts_with($type, 'application/problem+json') || ! is_array($problem)) {
                return [...$failures, "Status $status is not Problem Details."];
            }

            $code = $problem['code'] ?? null;

            if (! is_string($code) || ($problem['type'] ?? null) !== $api->errorTypeBase.$code) {
                $failures[] = 'type and code do not agree.';
            }

            if (($problem['status'] ?? null) !== $status) {
                $failures[] = 'status differs from the HTTP status.';
            }

            foreach (['title', 'instance'] as $member) {
                if (! is_string($problem[$member] ?? null)) {
                    $failures[] = "$member is missing.";
                }
            }

            return $failures;
        }

        $schemas = [];

        if (array_key_exists($status, $endpoint->responses)) {
            $schemas[] = $endpoint->responses[$status];
        }

        if ($status === 202 && $endpoint->proposalSchema !== null) {
            $schemas[] = $endpoint->proposalSchema;
        }

        if ($schemas === []) {
            return [...$failures, "Status $status is not declared."];
        }

        if ($schemas === [null]) {
            return $content === '' ? $failures : [...$failures, "Status $status has no body."];
        }

        if (! str_starts_with($type, 'application/json')) {
            return [...$failures, "Content-Type is $type."];
        }

        $body = json_decode($content, false);
        $best = null;

        foreach (array_filter($schemas) as $schema) {
            $error = $this->schemas->validate($api, $schema, $body);

            if ($error === null) {
                return $failures;
            }

            $best ??= array_map(
                fn ($issue): string => "$schema: {$issue->pointer} {$issue->code}",
                $this->issues->issues($error, ''),
            );
        }

        return [...$failures, ...($best ?? [])];
    }
}
