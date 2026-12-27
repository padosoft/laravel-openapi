<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\Signature;

/** A request as received or about to be sent: exactly what a signature can cover. */
final readonly class SignedRequest
{
    /** @var array<string, list<string>> */
    public array $headers;

    /**
     * @param  string  $targetUri  the full URI, with the query exactly as on the wire
     * @param  array<string, string|list<string>>  $headers  names are case-insensitive
     */
    public function __construct(
        public string $method,
        public string $targetUri,
        array $headers,
        public string $body,
    ) {
        $normal = [];

        foreach ($headers as $name => $values) {
            foreach ((array) $values as $value) {
                $normal[strtolower($name)][] = $value;
            }
        }

        $this->headers = $normal;
    }

    /** The combined field value of RFC 9421 section 2.1, or null when the field is absent. */
    public function header(string $name): ?string
    {
        $values = $this->headers[strtolower($name)] ?? null;

        if ($values === null) {
            return null;
        }

        return implode(', ', array_map(static fn (string $v): string => trim($v, " \t"), $values));
    }
}
