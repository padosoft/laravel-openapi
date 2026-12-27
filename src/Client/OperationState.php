<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

use stdClass;
use UnexpectedValueException;

/** Long work as the server last described it. */
final readonly class OperationState
{
    /**
     * @param  stdClass|null  $progress  `percent`, and `stage` and `message` when they are known.
     * @param  mixed  $result  The decoded JSON; `wait()` gives it typed.
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $status,
        public ?stdClass $progress,
        public ?stdClass $cost,
        public mixed $result,
        public ?stdClass $error,
        public string $createdAt,
        public ?string $finishedAt,
    ) {}

    public static function from(mixed $body): self
    {
        $value = Decode::record($body);

        if (($value->object ?? null) !== 'operation') {
            throw new UnexpectedValueException('Expected an operation.');
        }

        $record = static fn (mixed $field): stdClass => Decode::record($field);

        return new self(
            Decode::string($value->id ?? null),
            Decode::string($value->kind ?? null),
            Decode::string($value->status ?? null),
            Decode::nullable($value->progress ?? null, $record),
            Decode::nullable($value->cost ?? null, $record),
            $value->result ?? null,
            Decode::nullable($value->error ?? null, $record),
            Decode::string($value->created_at ?? null),
            Decode::nullable($value->finished_at ?? null, static fn (mixed $at): string => Decode::string($at)),
        );
    }
}
