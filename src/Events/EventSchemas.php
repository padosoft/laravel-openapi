<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use InvalidArgumentException;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use Padosoft\OpenApi\Validation\ComplexityGuard;
use Padosoft\OpenApi\Validation\SchemaStore;
use stdClass;

/** The data schemas this application knows, by wire type. */
final class EventSchemas
{
    /** @var array<string, stdClass> */
    private array $schemas = [];

    private readonly Validator $validator;

    private readonly ComplexityGuard $guard;

    public function __construct()
    {
        $this->validator = self::validator(new Validator);

        $this->guard = new ComplexityGuard(new SchemaStore);
    }

    /**
     * References must stay inside the schema ("#" or "#/..."): the cost of checking data is
     * worked out before it is checked, and nothing else can be followed then.
     *
     * @param  array<string, mixed>|string  $schema  a JSON Schema as an array, as JSON text or as a file path
     */
    public function register(string $type, array|string $schema): void
    {
        if (is_string($schema) && ! str_starts_with(ltrim($schema), '{')) {
            $schema = is_file($schema) ? (string) file_get_contents($schema) : '';
        }

        $decoded = json_decode(is_string($schema) ? $schema : json_encode($schema, JSON_THROW_ON_ERROR), false, 512);

        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException("The schema for $type is not a JSON object.");
        }

        self::assertSelfContained($type, $decoded, true);

        $this->schemas[$type] = $decoded;
    }

    public function get(string $type): ?stdClass
    {
        return $this->schemas[$type] ?? null;
    }

    /**
     * True when checking this data would try more branches than the limit. To be asked before
     * any work that walks the data along the schema.
     */
    public function tooComplex(string $type, ?stdClass $data, int $branches = 1024): bool
    {
        $schema = $this->get($type);

        return $schema !== null && $this->guard->tooComplexFor($schema, $data, $branches);
    }

    /** @return list<array{path: string, rule: string}> empty when valid or when the type is unknown */
    public function validate(CloudEvent $event, int $branches = 1024): array
    {
        $schema = $this->get($event->type);

        if ($schema === null) {
            return [];
        }

        if ($this->tooComplex($event->type, $event->data, $branches)) {
            return [['path' => 'data', 'rule' => 'too_complex']];
        }

        $error = $this->validator->validate($event->data, $schema)->error();

        return $error instanceof ValidationError ? self::leaves($error) : [];
    }

    private static function assertSelfContained(string $type, mixed $node, bool $root): void
    {
        foreach ($node instanceof stdClass ? get_object_vars($node) : (is_array($node) ? $node : []) as $name => $child) {
            $outside = is_string($child) && match ($name) {
                '$ref' => $child !== '#' && ! str_starts_with($child, '#/'),
                '$dynamicRef', '$recursiveRef' => true,
                // A nested id would give "#/..." below it another meaning.
                '$id' => ! $root,
                default => false,
            };

            if ($outside) {
                throw new InvalidArgumentException("The schema for $type may only refer to itself with \"#\" or \"#/...\": $name is not supported.");
            }

            self::assertSelfContained($type, $child, false);
        }
    }

    /**
     * For data about to be sent: every field that is wrong is reported, and nothing is changed
     * or dropped. A type without a schema passes.
     *
     * @throws InvalidEvent
     */
    public function assertSendable(string $type, mixed $data, int $branches = 1024): void
    {
        $schema = $this->get($type);

        if ($schema === null) {
            return;
        }

        if ($this->guard->tooComplexFor($schema, $data, $branches)) {
            throw new InvalidEvent([['path' => 'data', 'rule' => 'too_complex']], $type);
        }

        $error = self::validator(new Validator(max_errors: 20, stop_at_first_error: false))->validate($data, $schema)->error();

        if ($error instanceof ValidationError) {
            throw new InvalidEvent(array_slice(array_values(array_unique(self::fields($error), SORT_REGULAR)), 0, 20), $type);
        }
    }

    /**
     * Like leaves(), with the missing and the unknown fields named one by one.
     *
     * @return list<array{path: string, rule: string}>
     */
    private static function fields(ValidationError $error): array
    {
        $subErrors = array_filter($error->subErrors(), static fn (mixed $e): bool => $e instanceof ValidationError);

        if ($subErrors !== []) {
            return array_merge(...array_values(array_map(self::fields(...), $subErrors)));
        }

        $args = $error->args();
        [$names, $rule] = match ($error->keyword()) {
            'required' => [$args['missing'] ?? null, 'required'],
            'additionalProperties', 'unevaluatedProperties' => [$args['properties'] ?? null, 'is not in the schema'],
            default => [null, $error->keyword()],
        };
        $path = ['data', ...$error->data()->fullPath()];

        if (! is_array($names) || $names === []) {
            return [['path' => implode('.', $path), 'rule' => $error->keyword()]];
        }

        return array_values(array_map(static fn (mixed $name): array => [
            'path' => implode('.', [...$path, mb_substr(is_scalar($name) ? (string) $name : '?', 0, 100)]),
            'rule' => $rule,
        ], $names));
    }

    private static function validator(Validator $validator): Validator
    {
        // As for requests: checking must not change the data, so no `default` is written into it.
        foreach (['allowDefaults', 'allowFilters', 'allowMappers', 'allowDataKeyword'] as $option) {
            $validator->parser()->setOption($option, false);
        }

        return $validator;
    }

    /** @return list<array{path: string, rule: string}> */
    private static function leaves(ValidationError $error): array
    {
        $issues = [];

        foreach (array_filter($error->subErrors(), static fn (mixed $e): bool => $e instanceof ValidationError) as $sub) {
            array_push($issues, ...self::leaves($sub));
        }

        return $issues !== [] ? $issues : [[
            'path' => implode('.', ['data', ...$error->data()->fullPath()]),
            'rule' => $error->keyword(),
        ]];
    }
}
