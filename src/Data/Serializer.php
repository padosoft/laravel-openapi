<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Data;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonSerializable;
use ReflectionClass;
use stdClass;
use UnexpectedValueException;

/** Turns data classes into decoded JSON: objects stay objects, even when empty. */
final class Serializer
{
    /**
     * @param  ListOf|MapOf|AsObject|null  $shape  What an array in the value stands for. Without it, a
     *                                             list is an array and every other array an object.
     */
    public function toWire(mixed $value, ListOf|MapOf|AsObject|null $shape = null): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($shape instanceof AsObject && is_array($value)) {
            return (object) array_map($this->toWire(...), $value);
        }

        if ($shape instanceof ListOf && is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->item($item, $shape), array_values($value));
        }

        if ($shape instanceof MapOf && (is_array($value) || $value instanceof stdClass)) {
            return (object) array_map(fn (mixed $item): mixed => $this->item($item, $shape), (array) $value);
        }

        if ($value instanceof Data) {
            return $this->data($value);
        }

        if ($value instanceof OpenEnum || $value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }

        if (is_array($value)) {
            return array_is_list($value)
                ? array_map($this->toWire(...), $value)
                : (object) array_map($this->toWire(...), $value);
        }

        if ($value instanceof stdClass) {
            return (object) array_map($this->toWire(...), get_object_vars($value));
        }

        if ($value instanceof JsonSerializable) {
            return $this->toWire($value->jsonSerialize());
        }

        throw new UnexpectedValueException('An answer holds a value that has no JSON form: '.get_debug_type($value));
    }

    private function item(mixed $value, ListOf|MapOf $shape): mixed
    {
        return $this->toWire($value, is_string($shape->type) ? null : $shape->type);
    }

    private function data(Data $data): stdClass
    {
        $result = new stdClass;
        $class = new ReflectionClass($data);

        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $value = $class->getProperty($parameter->getName())->getValue($data);

            if ($value === Missing::Value) {
                continue;
            }

            $shape = $parameter->getAttributes(ListOf::class)[0]
                ?? $parameter->getAttributes(MapOf::class)[0]
                ?? $parameter->getAttributes(AsObject::class)[0]
                ?? null;

            $result->{Fields::wireName($parameter)} = $this->toWire($value, $shape?->newInstance());
        }

        return $result;
    }
}
