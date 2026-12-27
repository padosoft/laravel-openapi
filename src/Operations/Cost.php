<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Operations;

final readonly class Cost
{
    /** @param string $amount Decimal text, for example "0.42". */
    public function __construct(public string $amount, public string $currency) {}
}
