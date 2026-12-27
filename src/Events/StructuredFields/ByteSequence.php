<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/** An sf-binary; holds the decoded bytes. */
final readonly class ByteSequence
{
    public function __construct(public string $bytes) {}
}
