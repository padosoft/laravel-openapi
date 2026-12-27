<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Client;

use Padosoft\OpenApi\Client\Decode;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class DecodeTest extends TestCase
{
    public function test_values_of_the_declared_type_pass(): void
    {
        $this->assertSame(2, Decode::int(2.0));
        $this->assertSame(2.0, Decode::float(2));
        $this->assertSame([1, null], Decode::listOf([1, null], static fn (mixed $item): ?int => Decode::nullable($item, Decode::int(...))));
        $this->assertSame(['a' => 'b'], Decode::mapOf((object) ['a' => 'b'], Decode::string(...)));
    }

    public function test_another_type_throws(): void
    {
        foreach ([
            fn () => Decode::int(2.5),
            fn () => Decode::string(1),
            fn () => Decode::bool('true'),
            fn () => Decode::record([]),
            fn () => Decode::listOf((object) [], Decode::string(...)),
        ] as $decode) {
            try {
                $decode();
                $this->fail('Accepted.');
            } catch (UnexpectedValueException $error) {
                $this->assertStringStartsWith('Expected ', $error->getMessage());
            }
        }
    }
}
