<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use BackedEnum;
use LogicException;
use Padosoft\OpenApi\Problems\Issue;
use Padosoft\OpenApi\Problems\Problems;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use stdClass;

/** Builds data classes from decoded JSON that has already passed its schema. */
final class Hydrator
{
    /**
     * @template T of Data
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function hydrate(string $class, stdClass $value, string $pointer = ''): Data
    {
        $arguments = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $wire = Fields::wireName($parameter);
            $at = $pointer.'/'.str_replace(['~', '/'], ['~0', '~1'], $wire);

            if (property_exists($value, $wire)) {
                $arguments[] = $this->value($parameter, $value->{$wire}, $at);
            } elseif ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } else {
                // The schema allows leaving out a field that the class requires: the two disagree.
                throw new LogicException("$class has no value for the field $wire.");
            }
        }

        return new $class(...$arguments);
    }

    private function value(ReflectionParameter $parameter, mixed $value, string $pointer): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = $parameter->getType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        $names = [];

        foreach ($types as $candidate) {
            if ($candidate instanceof ReflectionNamedType && ! in_array($candidate->getName(), ['null', Missing::class], true)) {
                $names[] = $candidate->getName();
            }
        }

        $name = count($names) === 1 ? $names[0] : 'mixed';

        if ($name === 'array') {
            $shape = $parameter->getAttributes(ListOf::class)[0] ?? $parameter->getAttributes(MapOf::class)[0] ?? null;

            if ($shape !== null) {
                return $this->shaped($shape->newInstance(), $value, $pointer);
            }
        }

        return $this->typed($name, $value, $pointer);
    }

    /** A value of another kind than its shape stays as it is: the schema has passed it. */
    private function shaped(string|ListOf|MapOf|AsObject $shape, mixed $value, string $pointer): mixed
    {
        if (is_string($shape)) {
            return $this->typed($shape, $value, $pointer);
        }

        if ($shape instanceof ListOf && is_array($value)) {
            $items = array_values($value);

            return array_map(
                fn (mixed $item, int $index): mixed => $this->shaped($shape->type, $item, "$pointer/$index"),
                $items,
                array_keys($items),
            );
        }

        if ($shape instanceof MapOf && $value instanceof stdClass) {
            $result = [];

            foreach (get_object_vars($value) as $key => $item) {
                $result[$key] = $this->shaped($shape->type, $item, "$pointer/$key");
            }

            return $result;
        }

        return $value;
    }

    private function typed(string $type, mixed $value, string $pointer): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($type === 'int' && is_float($value)) {
            // JSON Schema counts 2.0 as an integer. Numbers beyond the PHP range are refused.
            if ($value < -9.2e18 || $value > 9.2e18) {
                throw Problems::validation([new Issue($pointer, 'too_big', 'The number is too large.')]);
            }

            return (int) $value;
        }

        if ($type === 'float' && is_int($value)) {
            return (float) $value;
        }

        if (is_subclass_of($type, Data::class) && $value instanceof stdClass) {
            return $this->hydrate($type, $value, $pointer);
        }

        if (is_subclass_of($type, OpenEnum::class) && is_string($value)) {
            return $type::from($value);
        }

        if (is_subclass_of($type, BackedEnum::class) && (is_string($value) || is_int($value))) {
            return $type::from($value);
        }

        return $value;
    }
}
