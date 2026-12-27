<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Identity;

/** Who is calling, as proven by the application's sign-in. */
final readonly class Actor
{
    /**
     * @param  list<string>  $scopes  What this call may do. For an agent acting for a person: what both may do.
     * @param  ?string  $onBehalfOf  Id of the person an agent acts for.
     */
    public function __construct(
        public string $id,
        public ActorKind $kind,
        public array $scopes = [],
        public ?string $onBehalfOf = null,
    ) {}
}
