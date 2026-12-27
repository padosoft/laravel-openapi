<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Client;

/** The few facts needed to call an endpoint. Generated. */
final readonly class ClientEndpoint
{
    /**
     * @param  list<int>  $statuses  The answers of success.
     * @param  bool  $idempotent  The endpoint takes an `Idempotency-Key`.
     * @param  bool  $approval  The answer can be a proposal that waits for a person.
     * @param  array<string, class-string<ApiError>>  $errors  Classes of the declared errors by code.
     */
    public function __construct(
        public string $id,
        public string $method,
        public string $path,
        public array $statuses = [200],
        public bool $idempotent = false,
        public bool $approval = false,
        public array $errors = [],
    ) {}
}
