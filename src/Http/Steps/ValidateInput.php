<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Illuminate\Contracts\Config\Repository;
use JsonException;
use Padosoft\OpenApi\Data\Hydrator;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use Padosoft\OpenApi\Http\ValidatedRequest;
use Padosoft\OpenApi\Idempotency\Fingerprint;
use Padosoft\OpenApi\Pagination\CursorCodec;
use Padosoft\OpenApi\Pagination\CursorError;
use Padosoft\OpenApi\Pagination\PageRequest;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Problems\Problems;
use Padosoft\OpenApi\Validation\ComplexityGuard;
use Padosoft\OpenApi\Validation\IssueMapper;
use Padosoft\OpenApi\Validation\QueryString;
use Padosoft\OpenApi\Validation\SchemaStore;
use Padosoft\OpenApi\Validation\StringCoercer;
use stdClass;

/** Checks path, query, headers and body against their schemas and builds the typed input. */
final class ValidateInput implements Step
{
    public function __construct(
        private readonly SchemaStore $schemas,
        private readonly StringCoercer $coercer,
        private readonly IssueMapper $issues,
        private readonly Hydrator $hydrator,
        private readonly CursorCodec $cursors,
        private readonly ComplexityGuard $guard,
        private readonly Repository $config,
    ) {}

    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $endpoint = $exchange->endpoint;
        $request = $exchange->request;
        $issues = [];
        [$hasBody, $body] = $this->body($exchange);

        $route = $request->route();
        $path = [];

        foreach (is_object($route) ? $route->parameters() : [] as $name => $value) {
            // Parameters of the mount point, such as a tenant, are not part of the endpoint.
            if (is_string($value) && $this->property($exchange, $endpoint->paramsSchema, (string) $name) !== null) {
                $path[$name] = [$value];
            }
        }

        $query = $request->server->get('QUERY_STRING');
        $headers = [];

        if ($endpoint->headersSchema !== null) {
            $document = $this->schemas->document($exchange->api, $endpoint->headersSchema);

            foreach (array_keys((array) ($document->properties ?? [])) as $name) {
                $values = array_values(array_filter($request->headers->all(strtolower((string) $name)), is_string(...)));

                if ($values !== []) {
                    $headers[$name] = $values;
                }
            }
        }

        $wire = (object) [
            'params' => $this->part($exchange, 'params', $endpoint->paramsSchema, $path, $issues),
            'query' => $this->part($exchange, 'query', $endpoint->querySchema, QueryString::parse(is_string($query) ? $query : ''), $issues),
            'headers' => $this->part($exchange, 'headers', $endpoint->headersSchema, $headers, $issues),
        ];

        if ($endpoint->bodySchema === null) {
            if ($hasBody && $body !== '{}') {
                $issues[] = new Issue('/body', 'unknown_field', 'This request has no body.');
            }
        } elseif ($hasBody) {
            $wire->body = $body;
            $error = $this->schemas->validate($exchange->api, $endpoint->bodySchema, $body);

            if ($error !== null) {
                $issues = [...$issues, ...$this->issues->issues($error, '/body')];
            }
        } elseif ($endpoint->bodyRequired) {
            $issues[] = new Issue('/body', 'required', 'A body is required.');
        }

        if ($issues !== []) {
            throw Problems::validation($issues);
        }

        $exchange->validated = new ValidatedRequest($wire);
        $exchange->page = $this->page($exchange);
        $exchange->input = $this->hydrator->hydrate($endpoint->input, $wire);

        return $next($exchange);
    }

    /**
     * @return array{bool, mixed} Whether a body was sent, and the decoded value.
     */
    private function body(Exchange $exchange): array
    {
        $endpoint = $exchange->endpoint;
        $request = $exchange->request;
        $limit = $endpoint->maxBodyBytes ?? $this->config->get('openapi.max_body_bytes');
        $limit = is_numeric($limit) ? (int) $limit : 1_048_576;
        $length = $request->headers->get('Content-Length');

        if (is_numeric($length) && (int) $length > $limit) {
            throw Problems::payloadTooLarge();
        }

        $content = (string) $request->getContent();

        if (strlen($content) > $limit) {
            throw Problems::payloadTooLarge();
        }

        if ($content === '') {
            return [false, null];
        }

        if ($endpoint->bodySchema === null) {
            // Laravel's own test helpers (`getJson`, `deleteJson`) send `[]` when there is no data.
            return trim($content) === '[]' ? [false, null] : [true, trim($content)];
        }

        if (! $this->accepts($endpoint->contentTypes, (string) $request->headers->get('Content-Type'))) {
            $header = $endpoint->method === 'PATCH' ? 'Accept-Patch' : 'Accept';

            throw Problems::unsupportedMediaType([$header => implode(', ', $endpoint->contentTypes)]);
        }

        $depth = $this->limit('max_body_depth', 64);

        try {
            // Objects stay objects, so that `{}` and `[]` remain different. PHP counts one level more
            // than the number of objects and lists inside each other.
            $body = json_decode($content, false, $depth + 1, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if ($exception->getCode() === JSON_ERROR_DEPTH) {
                throw Problems::validation([new Issue('/body', 'too_deep', "No more than $depth objects and lists may be inside each other.")]);
            }

            throw Problems::invalidJson();
        }

        if ($this->guard->tooComplex($exchange->api, $endpoint->bodySchema, $body, $this->limit('max_union_branches', 1024))) {
            throw Problems::validation([new Issue('/body', 'too_complex', 'The value is nested in too many ways to be checked.')]);
        }

        return [true, $body];
    }

    /**
     * @param  int<1, 100000>  $default
     * @return int<1, 100000>
     */
    private function limit(string $name, int $default): int
    {
        $value = $this->config->get("openapi.$name");

        return is_int($value) && $value > 0 ? min($value, 100_000) : $default;
    }

    /** @param list<string> $accepted */
    private function accepts(array $accepted, string $contentType): bool
    {
        $parts = explode(';', $contentType);
        $type = strtolower(trim(array_shift($parts)));

        foreach ($parts as $parameter) {
            [$name, $value] = explode('=', $parameter, 2) + [1 => ''];

            if (strtolower(trim($name)) === 'charset' && strtolower(trim($value, " \t\"")) !== 'utf-8') {
                return false;
            }
        }

        return in_array($type, array_map(strtolower(...), $accepted), true);
    }

    private function property(Exchange $exchange, ?string $file, string $name): stdClass|bool|null
    {
        if ($file === null) {
            return null;
        }

        $schema = $this->schemas->document($exchange->api, $file)->properties->{$name} ?? null;

        return $schema instanceof stdClass || is_bool($schema) ? $schema : null;
    }

    /**
     * Converts and validates one of the text parts of a request.
     *
     * @param  array<array-key, list<string>>  $values
     * @param  list<Issue>  $issues
     */
    private function part(Exchange $exchange, string $part, ?string $file, array $values, array &$issues): stdClass
    {
        $result = new stdClass;

        foreach ($values as $name => $given) {
            $name = (string) $name;
            $pointer = '/'.$part.'/'.str_replace(['~', '/'], ['~0', '~1'], $name);

            if (! mb_check_encoding([$name, ...$given], 'UTF-8') || str_contains($name, "\0")) {
                $issues[] = new Issue('/'.$part, 'invalid_encoding', 'A name or value is not valid text.');

                continue;
            }

            if ($file === null) {
                $issues[] = new Issue($pointer, 'unknown_field', 'The field is not known.');

                continue;
            }

            $result->{$name} = $this->coercer->coerce($exchange->api, $this->property($exchange, $file, $name), $file, $given);
        }

        if ($file !== null) {
            $error = $this->schemas->validate($exchange->api, $file, $result);

            if ($error !== null) {
                $issues = [...$issues, ...$this->issues->issues($error, '/'.$part)];
            }
        }

        return $result;
    }

    private function page(Exchange $exchange): ?PageRequest
    {
        $pagination = $exchange->endpoint->pagination;

        if ($pagination === null) {
            return null;
        }

        $wire = $exchange->wire();
        $filters = (array) $wire->query;
        $limit = $filters[$pagination->limitParameter] ?? $pagination->defaultLimit;
        $cursor = $filters[$pagination->cursorParameter] ?? null;
        unset($filters[$pagination->limitParameter], $filters[$pagination->cursorParameter]);

        // The list is the endpoint, the tenant, the mount point and the path parameters; the filters are the rest of the query.
        $list = Fingerprint::of([
            $exchange->endpoint->api,
            $exchange->endpoint->id,
            $exchange->isPublic() ? null : $exchange->tenant()->id,
            $exchange->mount(),
            $wire->params,
        ]);
        $filterHash = Fingerprint::of((object) $filters);
        $position = null;

        if (is_string($cursor)) {
            $position = $this->cursors->decode($cursor, $list, $filterHash);

            if ($position instanceof CursorError) {
                throw Problems::validation([new Issue('/query/'.$pagination->cursorParameter, $position->value, $position->message())]);
            }
        }

        return new PageRequest(is_int($limit) ? min($limit, $pagination->maxLimit) : $pagination->defaultLimit, $position, $list, $filterHash, $this->cursors);
    }
}
