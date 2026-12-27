<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use stdClass;

/**
 * Builds new events. An event built while another is being handled copies its correlation id,
 * names it as its cause and raises the hop count.
 */
final readonly class EventFactory
{
    public function __construct(private EventContext $context, private ?string $source = null) {}

    /**
     * @param  string  $type  the wire type, ending in the version: "com.example.thing.happened.v1"
     * @param  array<string, mixed>|stdClass  $data
     * @param  CloudEvent|null  $causedBy  needed only outside a handler, for example in a queued job
     */
    public function make(
        string $type,
        array|stdClass $data,
        ?string $subject = null,
        ?string $source = null,
        ?string $dataSchema = null,
        ?CloudEvent $causedBy = null,
    ): CloudEvent {
        if (preg_match('/\.v[1-9]\d*$/D', $type) !== 1) {
            throw new InvalidArgumentException('An event type ends in its version, for example ".v1".');
        }

        $data = json_decode(json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
        $id = self::uuid7();
        $parent = $causedBy ?? $this->context->current();

        return new CloudEvent(
            id: $id,
            source: $source ?? $this->source ?? throw new InvalidArgumentException('No event source is configured.'),
            type: $type,
            data: $data instanceof stdClass ? $data : new stdClass,
            time: Carbon::now('UTC')->toDateTimeImmutable(),
            subject: $subject,
            dataSchema: $dataSchema,
            dataContentType: 'application/json',
            correlationId: $parent === null ? $id : ($parent->correlationId ?? $parent->id),
            causationId: $parent?->id,
            hopCount: $parent === null ? 0 : $parent->hopCount + 1,
        );
    }

    private static function uuid7(): string
    {
        $bytes = substr(pack('J', (int) Carbon::now()->getPreciseTimestamp(3)), 2).random_bytes(10);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}
