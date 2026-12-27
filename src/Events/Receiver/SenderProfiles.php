<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Receiver;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Padosoft\OpenApi\Events\Security\CanonicalUrl;
use Padosoft\OpenApi\Events\Signature\EventVerifier;
use Padosoft\OpenApi\Events\Signature\HttpVerifier;
use Padosoft\OpenApi\Events\Signature\KeyChain;
use Padosoft\OpenApi\Events\Signature\KeySet;
use Padosoft\OpenApi\Events\Signature\RemoteKeySet;

/** Builds sender profiles from openapi-events.receiver.profiles. */
final readonly class SenderProfiles
{
    public function __construct(private Container $container) {}

    public function get(string $name): SenderProfile
    {
        $config = $this->container->make('config');
        $profile = $config->get("openapi-events.receiver.profiles.$name");

        if (! is_array($profile)) {
            throw new InvalidArgumentException("Unknown webhook sender profile: $name");
        }

        $urls = array_map(
            static fn (string $url): string => (CanonicalUrl::parse($url)
                ?? throw new InvalidArgumentException("openapi-events.receiver.profiles.$name.url holds something that is not an address: a full http(s) URL is needed."))->url,
            $this->required($profile, $name, 'url'),
        );
        $sources = $this->required($profile, $name, 'allowed_sources');
        // With one sender the handlers are the list: a type without one does nothing.
        $onlySender = count((array) $config->get('openapi-events.receiver.profiles')) === 1;
        $types = $onlySender && ($profile['allowed_types'] ?? []) === []
            ? ['*']
            : $this->required($profile, $name, 'allowed_types');

        if (is_string($profile['verifier'] ?? null)) {
            $verifier = $this->container->make($profile['verifier']);

            return $verifier instanceof EventVerifier
                ? new SenderProfile($verifier, $urls, $sources, $types)
                : throw new InvalidArgumentException("The verifier of profile $name is not an EventVerifier.");
        }

        $resolvers = [];

        if (is_string($profile['keys'] ?? null) && $profile['keys'] !== '') {
            // Keys from our own configuration may include HMAC secrets.
            $resolvers[] = KeySet::fromJwkSet($profile['keys'], allowSecrets: true);
        }

        if (is_string($profile['jwks_url'] ?? null) && $profile['jwks_url'] !== '') {
            $resolvers[] = $this->container->make(RemoteKeySet::class, ['url' => $profile['jwks_url']]);
        }

        if ($resolvers === []) {
            throw new InvalidArgumentException("Profile $name needs keys, jwks_url or verifier.");
        }

        $max = $config->get('openapi-events.receiver.max_bytes');
        $tolerance = $config->get('openapi-events.receiver.tolerance');

        return new SenderProfile(new HttpVerifier(
            new KeyChain(...$resolvers),
            is_numeric($max) ? (int) $max : 1_048_576,
            is_numeric($tolerance) ? (int) $tolerance : 300,
        ), $urls, $sources, $types);
    }

    /**
     * A setting without a default: a string, or a list of strings, none of them empty.
     *
     * @param  array<array-key, mixed>  $profile
     * @return non-empty-list<string>
     */
    private function required(array $profile, string $name, string $key): array
    {
        $values = [];

        foreach ((array) ($profile[$key] ?? []) as $value) {
            $values[] = is_string($value) && $value !== ''
                ? $value
                : throw new InvalidArgumentException("openapi-events.receiver.profiles.$name.$key must hold strings.");
        }

        return $values === []
            ? throw new InvalidArgumentException("Set openapi-events.receiver.profiles.$name.$key.")
            : $values;
    }
}
