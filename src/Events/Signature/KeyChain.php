<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

/** Asks several resolvers in turn. */
final readonly class KeyChain implements KeyResolver
{
    /** @var list<KeyResolver> */
    private array $resolvers;

    public function __construct(KeyResolver ...$resolvers)
    {
        $this->resolvers = array_values($resolvers);
    }

    public function find(string $keyId): ?VerificationKey
    {
        foreach ($this->resolvers as $resolver) {
            if (($key = $resolver->find($keyId)) !== null) {
                return $key;
            }
        }

        return null;
    }
}
