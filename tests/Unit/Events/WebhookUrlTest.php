<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Events;

use Padosoft\OpenApi\Events\Security\EndpointGuard;
use Padosoft\OpenApi\Events\Security\Resolver;
use Padosoft\OpenApi\Events\Security\UnsafeTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The canonical form is what is signed and sent, and the TypeScript package must write the
 * same one. The expected values come from running its canonicalWebhookUrl.
 */
final class WebhookUrlTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function urls(): iterable
    {
        /** @var array{cases: list<array{input: string, canonical: string|null}>} $table */
        $table = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Vectors/webhook-urls.json'), true, 16, JSON_THROW_ON_ERROR);

        foreach ($table['cases'] as $index => $case) {
            yield $index.' '.substr((string) json_encode($case['input'], JSON_UNESCAPED_SLASHES), 0, 80) => [$case['input'], $case['canonical']];
        }
    }

    #[DataProvider('urls')]
    public function test_same_canonical_form_as_typescript(string $input, ?string $canonical): void
    {
        // Every name leads to a public address: only the form is tested here.
        $guard = new EndpointGuard(new class implements Resolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        if ($canonical === null) {
            $this->expectException(UnsafeTarget::class);
        }

        self::assertSame($canonical, $guard->inspect($input)->url);
    }
}
