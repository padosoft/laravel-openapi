<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Uri;
use Opis\JsonSchema\Validator;
use Padosoft\OpenApi\Definition\Api;
use RuntimeException;
use stdClass;

/**
 * Loads the schema files of an API and validates with them (JSON Schema 2020-12).
 * The validator gets the files with their tagged unions rewritten, everything else reads them as
 * they are. It only holds parsed files, so one instance can serve every request of a worker.
 */
final class SchemaStore
{
    private readonly Validator $validator;

    /** @var array<string, stdClass> */
    private array $documents = [];

    /** @var array<string, Api> By the base URI of their schemas. */
    private array $registered = [];

    private readonly TaggedUnions $unions;

    /** @var array<int, stdClass> Schemas inside a file that are judged on their own. */
    private array $parts = [];

    public function __construct()
    {
        $this->validator = new Validator(max_errors: 100, stop_at_first_error: false);

        // Opis would write `default` values into the data: a field that was not sent must stay absent.
        $this->validator->parser()->setOption('allowDefaults', false);
        $this->validator->parser()->setOption('allowFilters', false);
        $this->validator->parser()->setOption('allowMappers', false);
        $this->validator->parser()->setOption('allowDataKeyword', false);
        $this->unions = new TaggedUnions($this);
    }

    public function document(Api $api, string $file): stdClass
    {
        $path = rtrim($api->schemaDirectory, '/\\').'/'.$file;

        if (! isset($this->documents[$path])) {
            $content = is_file($path) ? file_get_contents($path) : false;

            if ($content === false) {
                throw new RuntimeException("Schema file not found: $path");
            }

            $document = json_decode($content, false, 512, JSON_THROW_ON_ERROR);

            if (! $document instanceof stdClass) {
                throw new RuntimeException("Schema file is not an object: $path");
            }

            $this->documents[$path] = $document;
        }

        return $this->documents[$path];
    }

    /**
     * Follows a `$ref` of the forms `File.json`, `File.json#/$defs/x` and `#/$defs/x`.
     *
     * @return array{stdClass, string} The target and the file that holds it.
     */
    public function reference(Api $api, string $reference, string $currentFile): array
    {
        [$file, $fragment] = explode('#', $reference, 2) + [1 => ''];
        $file = $file === '' ? $currentFile : str_replace($api->schemaBase, '', $file);
        $target = $this->document($api, $file);

        foreach (array_filter(explode('/', $fragment), fn (string $part): bool => $part !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));
            $target = is_array($target) ? ($target[$part] ?? null) : ($target instanceof stdClass ? ($target->{$part} ?? null) : null);
        }

        if (! $target instanceof stdClass) {
            throw new RuntimeException("Schema reference not found: $reference");
        }

        return [$target, $file];
    }

    /** The union under `anyOf` or `oneOf` of a schema held by the file, if it is tagged. */
    public function taggedUnion(Api $api, stdClass $node, string $keyword, string $file): ?TaggedUnion
    {
        return $this->unions->of($api, $node, $keyword, $file);
    }

    /** Null when the value is valid. */
    public function validate(Api $api, string $file, mixed $value): ?ValidationError
    {
        $this->register($api);

        return $this->validator->validate($value, $api->schemaBase.$file)->error();
    }

    /**
     * Whether the value satisfies one schema inside a file, such as an `if`.
     */
    public function satisfies(Api $api, stdClass $schema, string $file, mixed $value): bool
    {
        $key = spl_object_id($schema);

        if (! isset($this->parts[$key])) {
            // A file of its own: references into the file it came from must name that file.
            $alone = $this->unions->rewrite($api, $this->named($schema, $file), $file);
            assert($alone instanceof stdClass);
            $alone->{'$id'} = $api->schemaBase.'openapi-part-'.$key.'.json';
            $this->parts[$key] = $alone;
        }

        $this->register($api);

        return $this->validator->validate($value, $this->parts[$key])->isValid();
    }

    private function named(mixed $node, string $file): mixed
    {
        if (is_array($node)) {
            return array_map(fn (mixed $child): mixed => $this->named($child, $file), $node);
        }

        if (! $node instanceof stdClass) {
            return $node;
        }

        $result = (object) array_map(fn (mixed $child): mixed => $this->named($child, $file), get_object_vars($node));

        if (is_string($node->{'$ref'} ?? null) && str_starts_with($node->{'$ref'}, '#')) {
            $result->{'$ref'} = $file.$node->{'$ref'};
        }

        return $result;
    }

    private function register(Api $api): void
    {
        if (! isset($this->registered[$api->schemaBase])) {
            $this->registered[$api->schemaBase] = $api;
            $this->validator->resolver()?->registerProtocol(
                (string) parse_url($api->schemaBase, PHP_URL_SCHEME),
                fn (Uri $uri): mixed => $this->load((string) $uri),
            );
        }
    }

    /** A schema file as the validator asks for it, by its URI. */
    private function load(string $uri): mixed
    {
        $found = null;

        foreach ($this->registered as $base => $api) {
            if (str_starts_with($uri, $base) && strlen($base) > strlen($found->schemaBase ?? '')) {
                $found = $api;
            }
        }

        if ($found === null) {
            return null;
        }

        // The validator adds an empty fragment.
        $file = explode('#', substr($uri, strlen($found->schemaBase)), 2)[0];

        return $this->unions->rewrite($found, $this->document($found, $file), $file);
    }
}
