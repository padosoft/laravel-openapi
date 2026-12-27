<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit\Client;

use InvalidArgumentException;
use Padosoft\OpenApi\Client\Encode;
use PHPUnit\Framework\TestCase;

final class EncodeTest extends TestCase
{
    public function test_a_list_repeats_its_name_and_nothing_is_written_for_null(): void
    {
        $this->assertSame('?tag=a%20b&tag=c&deleted=false', Encode::query(['tag' => ['a b', 'c'], 'deleted' => false, 'after' => null]));
        $this->assertSame('', Encode::query([]));
    }

    public function test_a_nested_value_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Encode::query(['filter' => [(object) ['a' => 1]]]);
    }
}
