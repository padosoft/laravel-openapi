<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Contracts;

use Padosoft\OpenApi\Identity\Actor;
use Padosoft\OpenApi\Identity\Tenant;
use Padosoft\OpenApi\Policy\Subject;

/** One for each kind of record, listed in `openapi.subjects`. */
interface SubjectResolver
{
    /** Null means no such record, or not visible to the actor: the answer is 404. */
    public function resolve(string $id, Actor $actor, Tenant $tenant): ?Subject;
}
