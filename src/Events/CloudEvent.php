<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/**
 * A CloudEvents 1.0 event whose data, when present, is a JSON object.
 *
 * Data is kept as stdClass so that an empty object stays an object on the wire.
 */
final readonly class CloudEvent
{
    public const SPEC_VERSION = '1.0';

    public const MEDIA_TYPE = 'application/cloudevents+json';

    public const BATCH_MEDIA_TYPE = 'application/cloudevents-batch+json';

    private const KNOWN = [
        'specversion', 'id', 'source', 'type', 'subject', 'time', 'datacontenttype', 'dataschema',
        'correlationid', 'causationid', 'hopcount', 'data', 'data_base64',
    ];

    /** @param array<string, string|int|bool> $extensions other extension attributes */
    public function __construct(
        public string $id,
        public string $source,
        public string $type,
        public ?stdClass $data = null,
        public ?DateTimeImmutable $time = null,
        public ?string $subject = null,
        public ?string $dataSchema = null,
        public ?string $dataContentType = null,
        public ?string $correlationId = null,
        public ?string $causationId = null,
        public int $hopCount = 0,
        public array $extensions = [],
    ) {
        $strings = [
            'id' => $id, 'source' => $source, 'type' => $type, 'subject' => $subject,
            'dataschema' => $dataSchema, 'correlationid' => $correlationId, 'causationid' => $causationId,
        ];

        foreach ($strings as $name => $value) {
            if ($value !== null && ! self::isString($value)) {
                throw InvalidEvent::at($name, 'must be a non-empty string without control characters');
            }
        }

        if (preg_match('/^(?:[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=]|%[0-9A-Fa-f]{2})+$/D', $source) !== 1) {
            throw InvalidEvent::at('source', 'must be a URI reference');
        }

        if ($dataSchema !== null && preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:[^\s#]*$/D', $dataSchema) !== 1) {
            throw InvalidEvent::at('dataschema', 'must be an absolute URI');
        }

        if ($dataContentType !== null
            && preg_match('~^[\w.+-]+/(?:json|[\w.+-]+\+json)(?:\s*;[\x20-\x7e]*)?$~iD', $dataContentType) !== 1) {
            throw InvalidEvent::at('datacontenttype', 'must be a JSON media type');
        }

        if ($hopCount < 0 || $hopCount > 2_147_483_647) {
            throw InvalidEvent::at('hopcount', 'must be a non-negative integer');
        }

        foreach ($extensions as $name => $value) {
            if (preg_match('/^[a-z0-9]+$/D', (string) $name) !== 1 || in_array($name, self::KNOWN, true)) {
                throw InvalidEvent::at('extensions', 'must use lower-case letters and digits, not a known name');
            }
        }

        // The CloudEvents Integer type.
        foreach ($extensions as $name => $value) {
            if (is_int($value) && ($value < -2_147_483_648 || $value > 2_147_483_647)) {
                throw InvalidEvent::at((string) $name, 'must fit 32 bits');
            }
        }
    }

    /** A CloudEvents String: UTF-8 without control characters. */
    private static function isString(string $value): bool
    {
        return preg_match('/^[^\x{00}-\x{1f}\x{7f}-\x{9f}]+$/uD', $value) === 1;
    }

    public function withData(?stdClass $data): self
    {
        return new self(
            $this->id, $this->source, $this->type, $data, $this->time, $this->subject, $this->dataSchema,
            $this->dataContentType, $this->correlationId, $this->causationId, $this->hopCount, $this->extensions,
        );
    }

    /**
     * The data as an array, for code that prefers one. Empty objects become empty arrays.
     *
     * @return array<array-key, mixed>
     */
    public function dataArray(): array
    {
        $array = json_decode(json_encode($this->data ?? new stdClass, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return is_array($array) ? $array : [];
    }

    public function toObject(): stdClass
    {
        $time = $this->time?->setTimezone(new DateTimeZone('UTC'));

        $attributes = [
            'specversion' => self::SPEC_VERSION,
            'id' => $this->id,
            'source' => $this->source,
            'type' => $this->type,
            'subject' => $this->subject,
            'time' => $time?->format($time->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z'),
            'datacontenttype' => $this->dataContentType ?? ($this->data === null ? null : 'application/json'),
            'dataschema' => $this->dataSchema,
            'correlationid' => $this->correlationId,
            'causationid' => $this->causationId,
            'hopcount' => $this->hopCount,
        ] + $this->extensions;

        $object = (object) array_filter($attributes, static fn (string|int|bool|null $v): bool => $v !== null);

        if ($this->data !== null) {
            $object->data = $this->data;
        }

        return $object;
    }

    public function toJson(): string
    {
        return self::encode($this->toObject());
    }

    /** @param list<CloudEvent> $events */
    public static function toBatchJson(array $events): string
    {
        return self::encode(array_map(static fn (self $event): stdClass => $event->toObject(), $events));
    }

    /** @param stdClass|list<stdClass> $value */
    private static function encode(stdClass|array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
