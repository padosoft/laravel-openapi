<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use DateTimeImmutable;
use JsonException;
use stdClass;

/**
 * Strict reading of the CloudEvents JSON format.
 *
 * A wrong type or a missing required attribute is refused. An attribute set to null counts
 * as absent. Binary data (data_base64) and data that is not a JSON object are refused.
 */
final class EventReader
{
    /**
     * @param  int<1, 100000>  $maxDepth  objects and lists inside each other
     *
     * @throws InvalidEvent
     */
    public static function single(string $json, int $maxDepth = 64): CloudEvent
    {
        $value = self::decode($json, $maxDepth);

        return $value instanceof stdClass
            ? self::event($value)
            : throw InvalidEvent::at('$', 'must be an object');
    }

    /**
     * @param  int<1, 100000>  $maxDepth  objects and lists inside each other
     * @return list<CloudEvent>
     *
     * @throws InvalidEvent
     */
    public static function batch(string $json, int $maxEvents = 100, int $maxDepth = 64): array
    {
        $value = self::decode($json, $maxDepth);

        if (! is_array($value)) {
            throw InvalidEvent::at('$', 'must be an array');
        }

        if (count($value) > $maxEvents) {
            throw InvalidEvent::at('$', 'has too many events');
        }

        $events = [];
        $issues = [];

        foreach (array_values($value) as $index => $entry) {
            try {
                $events[] = $entry instanceof stdClass
                    ? self::event($entry)
                    : throw InvalidEvent::at('$', 'must be an object');
            } catch (InvalidEvent $invalid) {
                foreach ($invalid->issues as $issue) {
                    $issues[] = ['path' => $index.'.'.$issue['path'], 'rule' => $issue['rule']];
                }
            }
        }

        return $issues === [] ? $events : throw new InvalidEvent($issues);
    }

    /** @param int<1, 100000> $maxDepth */
    private static function decode(string $json, int $maxDepth): mixed
    {
        try {
            // PHP counts one level more than the objects and lists inside each other.
            return json_decode($json, false, $maxDepth + 1, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidEvent::at('$', $exception->getCode() === JSON_ERROR_DEPTH ? 'too_deep' : 'must be valid JSON');
        }
    }

    private static function event(stdClass $object): CloudEvent
    {
        $attributes = array_filter((array) $object, static fn (mixed $v): bool => $v !== null);

        if (($attributes['specversion'] ?? null) !== CloudEvent::SPEC_VERSION) {
            throw InvalidEvent::at('specversion', 'must be "1.0"');
        }

        if (array_key_exists('data_base64', $attributes)) {
            throw InvalidEvent::at('data_base64', 'is not supported');
        }

        // An explicit "data": null is kept apart: it is allowed and means no data.
        $data = $attributes['data'] ?? null;

        if ($data !== null && ! $data instanceof stdClass) {
            throw InvalidEvent::at('data', 'must be an object');
        }

        $hopCount = $attributes['hopcount'] ?? 0;

        if (! is_int($hopCount)) {
            throw InvalidEvent::at('hopcount', 'must be an integer');
        }

        $id = self::text($attributes, 'id') ?? throw InvalidEvent::at('id', 'is required');
        $source = self::text($attributes, 'source') ?? throw InvalidEvent::at('source', 'is required');
        $type = self::text($attributes, 'type') ?? throw InvalidEvent::at('type', 'is required');
        $time = self::text($attributes, 'time');
        $subject = self::text($attributes, 'subject');
        $schema = self::text($attributes, 'dataschema');
        $contentType = self::text($attributes, 'datacontenttype');
        $correlation = self::text($attributes, 'correlationid');
        $causation = self::text($attributes, 'causationid');

        foreach (['specversion', 'id', 'source', 'type', 'time', 'subject', 'dataschema', 'datacontenttype',
            'correlationid', 'causationid', 'hopcount', 'data'] as $known) {
            unset($attributes[$known]);
        }

        $extensions = [];

        foreach ($attributes as $name => $value) {
            if (! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                throw InvalidEvent::at('extensions', 'must be strings, integers or booleans');
            }

            $extensions[(string) $name] = $value;
        }

        return new CloudEvent(
            $id, $source, $type, $data, $time === null ? null : self::time($time), $subject, $schema,
            $contentType, $correlation, $causation, $hopCount, $extensions,
        );
    }

    /** @param array<array-key, mixed> $attributes */
    private static function text(array $attributes, string $name): ?string
    {
        $value = $attributes[$name] ?? null;

        return $value === null || is_string($value) ? $value : throw InvalidEvent::at($name, 'must be a string');
    }

    /** RFC 3339 date-time, with fractions beyond microseconds cut off. */
    private static function time(string $text): DateTimeImmutable
    {
        $pattern = '/^(\d{4})-(\d\d)-(\d\d)[Tt]([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(\.\d+)?([Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D';

        if (preg_match($pattern, $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw InvalidEvent::at('time', 'must be an RFC 3339 timestamp');
        }

        $fraction = $m[7] === '' ? '' : substr($m[7], 0, 7);

        return new DateTimeImmutable("$m[1]-$m[2]-$m[3]T$m[4]:$m[5]:$m[6]$fraction$m[8]");
    }
}
