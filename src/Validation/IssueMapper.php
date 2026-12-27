<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use Opis\JsonSchema\Errors\ValidationError;
use Padosoft\OpenApi\Problems\Issue;
use stdClass;

/** Turns the error tree of the validator into one issue for each invalid field. */
final class IssueMapper
{
    private const CODES = [
        'type' => ['invalid_type', 'The value has the wrong type.'],
        'maxLength' => ['too_long', 'The text is too long.'],
        'minLength' => ['too_short', 'The text is too short.'],
        'maximum' => ['too_big', 'The number is too large.'],
        'exclusiveMaximum' => ['too_big', 'The number is too large.'],
        'minimum' => ['too_small', 'The number is too small.'],
        'exclusiveMinimum' => ['too_small', 'The number is too small.'],
        'multipleOf' => ['not_multiple', 'The number is not an accepted step.'],
        'maxItems' => ['too_many_items', 'There are too many items.'],
        'minItems' => ['too_few_items', 'There are too few items.'],
        'uniqueItems' => ['duplicate_items', 'Items must be different.'],
        'maxProperties' => ['too_many_fields', 'There are too many fields.'],
        'minProperties' => ['too_few_fields', 'There are too few fields.'],
        'pattern' => ['invalid_format', 'The text does not have the expected form.'],
        'format' => ['invalid_format', 'The text does not have the expected form.'],
        'enum' => ['invalid_value', 'The value is not one of the accepted values.'],
        'const' => ['invalid_value', 'The value is not one of the accepted values.'],
    ];

    /** @return list<Issue> */
    public function issues(ValidationError $error, string $root): array
    {
        $unique = [];

        foreach ($this->walk($error, $root) as $issue) {
            $unique[$issue->pointer."\n".$issue->code] = $issue;
        }

        return array_values($unique);
    }

    /** @return list<Issue> */
    private function walk(ValidationError $error, string $root): array
    {
        $keyword = $error->keyword();
        $pointer = $root;

        foreach ($error->data()->fullPath() as $segment) {
            $pointer .= '/'.$this->escape((string) $segment);
        }

        /** @var list<ValidationError> $children */
        $children = $error->subErrors();
        $args = $error->args();
        $schema = $error->schema()->info()->data();

        if ($schema instanceof stdClass && is_string($schema->{TaggedUnions::MARK} ?? null)) {
            return [$this->tag($schema, $schema->{TaggedUnions::MARK}, $error->data()->value(), $pointer)];
        }

        if ($keyword === 'anyOf' || $keyword === 'oneOf') {
            return $this->branches($children, $root, $pointer);
        }

        if ($keyword === 'required' || $keyword === 'dependentRequired') {
            return array_map(
                fn (string $name): Issue => new Issue($pointer.'/'.$this->escape($name), 'required', 'The field is required.'),
                $this->names($args['missing'] ?? []),
            );
        }

        if ($children === [] && ($keyword === 'additionalProperties' || $keyword === 'unevaluatedProperties')) {
            return array_map(
                fn (string $name): Issue => new Issue($pointer.'/'.$this->escape($name), 'unknown_field', 'The field is not known.'),
                $this->names($args['properties'] ?? []),
            );
        }

        if ($children !== []) {
            return array_merge(...array_map(fn (ValidationError $child): array => $this->walk($child, $root), $children));
        }

        [$code, $message] = self::CODES[$keyword] ?? ['invalid', 'The value is not accepted.'];

        return [new Issue($pointer, $code, $message)];
    }

    /** The tag of a tagged union names no branch: one issue, at the tag, with the names there are. */
    private function tag(stdClass $schema, string $name, mixed $value, string $pointer): Issue
    {
        if (! $value instanceof stdClass) {
            return new Issue($pointer, 'invalid_type', 'The value has the wrong type.');
        }

        $enum = $schema->properties->{$name} ?? null;
        $allowed = implode(', ', array_map(
            fn (mixed $tag): string => is_string($tag) ? $tag : (string) json_encode($tag),
            $enum instanceof stdClass && is_array($enum->enum ?? null) ? $enum->enum : [],
        ));
        $at = $pointer.'/'.$this->escape($name);

        return property_exists($value, $name)
            ? new Issue($at, 'invalid_value', "The value must be one of: $allowed.")
            : new Issue($at, 'required', "The field is required. It is one of: $allowed.");
    }

    /**
     * Reports the branch the caller most likely meant: the branches that failed only because the
     * value has another type, such as `null` in a nullable field, say nothing useful.
     *
     * @param  list<ValidationError>  $branches
     * @return list<Issue>
     */
    private function branches(array $branches, string $root, string $pointer): array
    {
        $best = null;

        foreach ($branches as $branch) {
            $issues = $this->walk($branch, $root);
            $otherType = count($issues) === 1 && $issues[0]->code === 'invalid_type' && $issues[0]->pointer === $pointer;

            if (! $otherType && $issues !== [] && ($best === null || count($issues) < count($best))) {
                $best = $issues;
            }
        }

        if ($best !== null) {
            return $best;
        }

        return $branches === []
            ? [new Issue($pointer, 'invalid', 'The value is not accepted.')]
            : [new Issue($pointer, 'invalid_type', 'The value has the wrong type.')];
    }

    /** @return list<string> */
    private function names(mixed $names): array
    {
        $result = [];

        foreach (is_array($names) ? $names : [] as $name) {
            if (is_string($name) || is_int($name)) {
                $result[] = (string) $name;
            }
        }

        return $result;
    }

    private function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
