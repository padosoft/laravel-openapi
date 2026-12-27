<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Operations;

use DateTimeImmutable;
use DateTimeZone;
use Padosoft\OpenApi\Data\Serializer;
use stdClass;

/** A long task. It has the same shape whatever it does. */
final readonly class Operation
{
    /**
     * @param  string  $location  Where the operation can be read.
     * @param  mixed  $result  Data of the type the endpoint declares, or null.
     * @param  array<string, mixed>|null  $error  A Problem Details object.
     * @param  int  $retryAfter  Seconds the caller should wait before asking again.
     */
    public function __construct(
        public string $id,
        public string $kind,
        public OperationStatus $status,
        public string $location,
        public DateTimeImmutable $createdAt,
        public ?Progress $progress = null,
        public ?Cost $cost = null,
        public mixed $result = null,
        public ?array $error = null,
        public ?DateTimeImmutable $finishedAt = null,
        public int $retryAfter = 2,
    ) {}

    /**
     * The body, the same in every API: its names do not follow the API's case style. In `progress`,
     * `stage` and `message` are left out when unknown, and `percent` is null.
     */
    public function toWire(Serializer $serializer): stdClass
    {
        $time = fn (?DateTimeImmutable $at): ?string => $at?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $error = $this->error;

        if ($error !== null && isset($error['title'])) {
            $error['detail'] ??= $error['title'];
        }

        $progress = ['percent' => $this->progress?->percent]
            + array_filter(['stage' => $this->progress?->stage, 'message' => $this->progress?->message], fn (?string $value): bool => $value !== null);

        return (object) [
            'object' => 'operation',
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $this->status->value,
            'progress' => (object) $progress,
            'cost' => $this->cost === null ? null : (object) ['amount' => $this->cost->amount, 'currency' => $this->cost->currency],
            'result' => $serializer->toWire($this->result),
            'error' => $serializer->toWire($error),
            'created_at' => $time($this->createdAt),
            'finished_at' => $time($this->finishedAt),
        ];
    }
}
