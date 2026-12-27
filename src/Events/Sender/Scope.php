<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Sender;

use InvalidArgumentException;

/**
 * Whom endpoints and events belong to, usually a tenant. An endpoint gets only the events of
 * its own scope.
 *
 * The stored key is a digest, so that two names never meet in the database, whatever its
 * collation says about case or trailing spaces.
 */
final readonly class Scope
{
    private function __construct(public string $key) {}

    /** For an application without tenants, or for events about nobody in particular. */
    public static function global(): self
    {
        return new self(hash('sha256', 'global'));
    }

    /** @param string $name the tenant's id */
    public static function of(string $name): self
    {
        return $name === ''
            ? throw new InvalidArgumentException('A scope needs a name. Write Scope::global() where no tenant is meant.')
            : new self(hash('sha256', 'of:'.$name));
    }
}
