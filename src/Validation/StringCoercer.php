<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Validation;

use Padosoft\OpenApi\Definition\Api;
use stdClass;

/**
 * Path, query and header values arrive as text. They are converted only when the schema asks for
 * another type and the text is an exact JSON literal of it. Anything else is left as it is, and the
 * validator reports it.
 */
final class StringCoercer
{
    public function __construct(private readonly SchemaStore $schemas) {}

    /** @param list<string> $values All values given for one name. */
    public function coerce(Api $api, stdClass|bool|null $schema, string $file, array $values): mixed
    {
        [$types, $array, $arrayFile] = $this->shape($api, $schema, $file);

        if (in_array('array', $types, true) && (count($values) > 1 || ! in_array('string', $types, true))) {
            $items = $array->items ?? null;
            [$itemTypes] = $this->shape($api, $items instanceof stdClass ? $items : null, $arrayFile);

            return array_map(fn (string $value): mixed => $this->convert($value, $itemTypes), $values);
        }

        // A name given twice for a single value stays a list, which the schema refuses.
        return count($values) === 1 ? $this->convert($values[0], $types) : $values;
    }

    /** @param list<string> $types */
    private function convert(string $value, array $types): mixed
    {
        if (in_array('string', $types, true)) {
            return $value;
        }

        if (in_array('boolean', $types, true) && ($value === 'true' || $value === 'false')) {
            return $value === 'true';
        }

        if ((in_array('integer', $types, true) || in_array('number', $types, true))
            && preg_match('/^-?(0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?$/', $value) === 1) {
            $number = json_decode($value);

            // Too large for an integer: keep the text rather than lose digits.
            if (is_float($number) && ! in_array('number', $types, true) && preg_match('/^-?\d+$/', $value) === 1) {
                return $value;
            }

            return $number;
        }

        return $value;
    }

    /**
     * The types a schema allows, and the schema that describes the array, if it allows one.
     *
     * @return array{list<string>, ?stdClass, string}
     */
    private function shape(Api $api, stdClass|bool|null $schema, string $file, int $depth = 0): array
    {
        if (! $schema instanceof stdClass || $depth > 16) {
            return [[], null, $file];
        }

        if (isset($schema->{'$ref'}) && is_string($schema->{'$ref'})) {
            [$target, $targetFile] = $this->schemas->reference($api, $schema->{'$ref'}, $file);

            return $this->shape($api, $target, $targetFile, $depth + 1);
        }

        $type = $schema->type ?? null;

        if (is_string($type) || is_array($type)) {
            $types = array_values(array_filter((array) $type, is_string(...)));

            return [$types, in_array('array', $types, true) ? $schema : null, $file];
        }

        if (property_exists($schema, 'const') || isset($schema->enum)) {
            $types = [];

            foreach (property_exists($schema, 'const') ? [$schema->const] : (array) $schema->enum as $value) {
                $types[] = match (true) {
                    is_string($value) => 'string',
                    is_bool($value) => 'boolean',
                    is_int($value) => 'integer',
                    is_float($value) => 'number',
                    default => 'null',
                };
            }

            return [array_values(array_unique($types)), null, $file];
        }

        $types = [];
        $array = null;
        $arrayFile = $file;

        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            foreach (is_array($schema->{$keyword} ?? null) ? $schema->{$keyword} : [] as $branch) {
                [$branchTypes, $branchArray, $branchFile] = $this->shape($api, $branch instanceof stdClass ? $branch : null, $file, $depth + 1);
                $types = array_values(array_unique([...$types, ...$branchTypes]));

                if ($branchArray !== null) {
                    [$array, $arrayFile] = [$branchArray, $branchFile];
                }
            }
        }

        return [$types, $array, $arrayFile];
    }
}
