<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

use InvalidArgumentException;

final readonly class Proposal
{
    /**
     * @param  string  $location  Where the caller can read the decision. Sent as `Location`.
     * @param  array<string, mixed>  $body  Fields of the proposal. `object` and `id` are added.
     */
    public function __construct(public string $id, public string $location, public array $body = [])
    {
        if ($location === '') {
            throw new InvalidArgumentException("The proposal $id has no location, so its decision could not be read.");
        }
    }
}
