<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

/** The record an action is about. */
final readonly class Subject
{
    /**
     * @param  int|string|null  $revision  Required for endpoints with `If-Match`.
     * @param  array<string, string>  $attributes  Facts the policy needs, for example an owner id.
     * @param  ?object  $record  The loaded record, so that the handler does not have to read it again.
     */
    public function __construct(
        public string $kind,
        public string $id,
        public int|string|null $revision = null,
        public Risk $risk = Risk::Low,
        public array $attributes = [],
        public ?object $record = null,
    ) {}
}
