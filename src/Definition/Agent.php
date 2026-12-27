<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** The agent policy of an endpoint, as declared in the definition. */
final readonly class Agent
{
    private function __construct(
        public bool $expose,
        public ?Effect $effect = null,
        public ?string $describe = null,
        public bool $untrustedContent = false,
        public ?string $reason = null,
    ) {}

    /** Agents are refused with 403. */
    public static function closed(?string $reason = null): self
    {
        return new self(false, reason: $reason);
    }

    public static function read(bool $untrustedContent = false): self
    {
        return new self(true, Effect::Read, untrustedContent: $untrustedContent);
    }

    /** @param string $describe Sentence for the approver. `{/body/title}` is a JSON Pointer into the input. */
    public static function write(string $describe, bool $untrustedContent = false): self
    {
        return new self(true, Effect::Write, $describe, $untrustedContent);
    }

    public static function propose(?string $describe = null, bool $untrustedContent = false): self
    {
        return new self(true, Effect::Propose, $describe, $untrustedContent);
    }
}
