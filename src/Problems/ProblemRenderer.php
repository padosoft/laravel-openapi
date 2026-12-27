<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

use Padosoft\OpenApi\Data\Serializer;
use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Definition\CaseStyle;
use Padosoft\OpenApi\Http\Answer;

/** Writes a problem as `application/problem+json` (RFC 9457). */
final class ProblemRenderer
{
    public function __construct(private readonly Serializer $serializer) {}

    public function render(ApiProblem $problem, ?Api $api, string $requestId): Answer
    {
        $codes = $api->codeCase ?? CaseStyle::Snake;
        $fields = $api->fieldCase ?? CaseStyle::Snake;
        $code = $problem->builtIn ? $codes->apply($problem->problemCode) : $problem->problemCode;

        $body = [
            'type' => $api === null ? 'about:blank' : $api->errorTypeBase.$code,
            'title' => $problem->title,
            'status' => $problem->status,
            // Clients may rely on it, so without a better text it repeats the title.
            'detail' => $problem->detail ?? $problem->title,
        ];

        $body['instance'] = 'urn:uuid:'.$requestId;
        $body['code'] = $code;

        if ($problem->details !== null) {
            $details = $problem->details;

            if ($problem->builtIn && is_array($details)) {
                $details = array_combine(array_map($fields->apply(...), array_map(strval(...), array_keys($details))), $details);
            }

            $body['details'] = $this->serializer->toWire($details);
        }

        if ($problem->issues !== []) {
            $body['issues'] = array_map(fn (Issue $issue): array => [
                'pointer' => $issue->pointer,
                'code' => $codes->apply($issue->code),
                'message' => $issue->message,
            ], $problem->issues);
        }

        if ($problem->resolution !== null) {
            $body['resolution'] = $problem->resolution;
        }

        $answer = Answer::json($problem->status, (object) $body)->withHeader('Content-Type', 'application/problem+json');

        foreach ($problem->headers as $name => $value) {
            $answer = $answer->withHeader($name, $value);
        }

        return $answer;
    }
}
