<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use InvalidArgumentException;

/** The bytes are not a valid event. Issues name paths and rules, never values. */
final class InvalidEvent extends InvalidArgumentException
{
    /** @param list<array{path: string, rule: string}> $issues */
    public function __construct(public readonly array $issues, ?string $type = null)
    {
        parent::__construct('Invalid CloudEvent'.($type === null ? '' : " $type").': '.implode(', ', array_map(
            static fn (array $i): string => $i['path'].' '.$i['rule'],
            $issues,
        )));
    }

    public static function at(string $path, string $rule): self
    {
        return new self([['path' => $path, 'rule' => $rule]]);
    }
}
