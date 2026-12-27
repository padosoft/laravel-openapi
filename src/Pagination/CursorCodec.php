<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Pagination;

/**
 * Signed cursors. A cursor holds the sort position and the hashes of its list and of its filters.
 * It is signed, not encrypted: do not put secrets in a position.
 */
final readonly class CursorCodec
{
    /** @param list<string> $keys The first one signs; all of them verify, so that a key can be changed. */
    public function __construct(private array $keys) {}

    /** @param array<string, int|float|string|bool|null> $position */
    public function encode(array $position, string $listHash, string $filterHash): string
    {
        $payload = self::base64((string) json_encode(['v' => 1, 's' => $listHash, 'f' => $filterHash, 'p' => (object) $position], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return $payload.'.'.$this->sign($payload, $this->keys[0]);
    }

    /**
     * The position held by a cursor, or why it is refused.
     *
     * @return array<string, int|float|string|bool|null>|CursorError
     */
    public function decode(string $cursor, string $listHash, string $filterHash): array|CursorError
    {
        $parts = explode('.', $cursor);

        if (count($parts) !== 2 || ! $this->verified($parts[0], $parts[1])) {
            return CursorError::Invalid;
        }

        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);

        if (! is_array($data) || ($data['v'] ?? null) !== 1 || ($data['s'] ?? null) !== $listHash || ! is_array($data['p'] ?? null)) {
            return CursorError::Invalid;
        }

        if (($data['f'] ?? null) !== $filterHash) {
            return CursorError::FiltersChanged;
        }

        $position = [];

        foreach ($data['p'] as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $position[(string) $name] = $value;
            }
        }

        return $position;
    }

    private function verified(string $payload, string $signature): bool
    {
        foreach ($this->keys as $key) {
            if (hash_equals($this->sign($payload, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    private function sign(string $payload, string $key): string
    {
        return self::base64(hash_hmac('sha256', $payload, hash_hmac('sha256', 'openapi.cursor', $key, true), true));
    }

    private static function base64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
