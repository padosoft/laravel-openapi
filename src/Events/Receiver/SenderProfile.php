<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

use Padosoft\OpenApi\Events\Signature\EventVerifier;

/** One sender this application accepts: how to verify it and what it may send. */
final readonly class SenderProfile
{
    /**
     * @param  non-empty-list<string>  $urls  our public addresses that this sender signs for
     * @param  non-empty-list<string>  $allowedSources  "*" means any
     * @param  non-empty-list<string>  $allowedTypes  "*" means any
     */
    public function __construct(
        public EventVerifier $verifier,
        public array $urls,
        private array $allowedSources,
        private array $allowedTypes,
    ) {}

    public function allowsSource(string $source): bool
    {
        return in_array('*', $this->allowedSources, true) || in_array($source, $this->allowedSources, true);
    }

    public function allowsType(string $type): bool
    {
        return in_array('*', $this->allowedTypes, true) || in_array($type, $this->allowedTypes, true);
    }
}
