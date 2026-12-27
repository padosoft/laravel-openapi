<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use DateTimeImmutable;
use Padosoft\OpenApi\Data\Hydrator;
use Padosoft\OpenApi\Data\Missing;
use Padosoft\OpenApi\Data\Serializer;
use Padosoft\OpenApi\Policy\DescribeTemplate;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\CreateBook\CreateBookBody;
use Padosoft\OpenApi\Tests\Fixtures\Generated\Books\EditBook\EditBookBody;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DataTest extends TestCase
{
    public function test_absent_null_and_empty_stay_apart_in_both_directions(): void
    {
        $hydrator = new Hydrator;
        $serializer = new Serializer;

        foreach (['{}', '{"subtitle":null}', '{"subtitle":"","labels":{}}', '{"tags":[],"published_on":"2000-01-01"}'] as $json) {
            $data = json_decode($json);

            $this->assertSame($json === '{"tags":[],"published_on":"2000-01-01"}' ? '{"tags":[],"published_on":"2000-01-01"}' : $json, json_encode($serializer->toWire($hydrator->hydrate(EditBookBody::class, $data))));
        }

        $data = json_decode('{}');
        $this->assertSame(Missing::Value, $hydrator->hydrate(EditBookBody::class, $data)->subtitle);
    }

    public function test_nested_values_become_classes(): void
    {
        $data = json_decode('{"title":"t","isbn":"i","authors":[{"name":"a","born":1900.0}],"published_on":null}');

        $body = (new Hydrator)->hydrate(CreateBookBody::class, $data);

        $this->assertSame(1900, $body->authors[0]->born);
        $this->assertNull($body->publishedOn);
        $this->assertSame(Missing::Value, $body->tags);
    }

    public function test_dates_are_written_in_utc(): void
    {
        $this->assertSame('2026-12-27T10:00:00Z', (new Serializer)->toWire(new DateTimeImmutable('2026-12-27T12:00:00+02:00')));
    }

    public function test_describe_sentences(): void
    {
        $input = json_decode('{"body":{"name":"a\nb\u202ec","list":[1,2],"flag":false,"none":null,"a/b":"slash","long":"'.str_repeat('x', 300).'"}}');
        assert($input instanceof stdClass);
        $fill = fn (string $template): string => (new DescribeTemplate)->fill($template, $input);

        $this->assertSame('Set a b c to [1,2] false null slash', $fill('Set {/body/name} to {/body/list} {/body/flag} {/body/none} {/body/a~1b}'));
        $this->assertSame('(not given) {literal}', $fill('{/body/other} {literal}'));
        $this->assertSame(201, mb_strlen($fill('{/body/long}')));
    }
}
