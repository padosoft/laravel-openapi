<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use Opis\JsonSchema\Validator;
use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Tests\Support\RandomUnions;
use Padosoft\OpenApi\Tests\Support\ReferenceValidator;
use Padosoft\OpenApi\Validation\SchemaStore;
use PHPUnit\Framework\TestCase;

/**
 * Checking only the branch that the tag names must accept and refuse exactly what checking every
 * branch does. Random schemas and values are judged by the rewrite, by opis on the plain files and by
 * a reference that follows the standard. The rewrite may differ from opis only where opis is wrong,
 * which happens with `unevaluatedProperties` and nowhere else.
 */
final class TaggedUnionEquivalenceTest extends TestCase
{
    private const SCHEMAS = 600;

    private const VALUES = 60;

    public function test_the_rewrite_judges_like_the_original(): void
    {
        $folder = sys_get_temp_dir().'/openapi-unions-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $base = 'https://openapi.invalid/random/';
        $api = new Api('Random', '1', 1, 'https://example.org/', $base, $folder, []);
        $random = new RandomUnions((int) (getenv('OPENAPI_TEST_SEED') ?: 20261227));
        $counts = ['accepted' => 0, 'refused' => 0, 'tagged' => 0, 'untagged' => 0, 'annotating' => 0, 'plain' => 0];

        try {
            for ($number = 0; $number < self::SCHEMAS; $number++) {
                $file = "s$number.json";
                $schema = $random->schema($file, $base);
                file_put_contents("$folder/$file", (string) json_encode($schema, JSON_PRETTY_PRINT));
                // New ones for each schema: both keep what they parsed, and the suite has 128 MB.
                $store = new SchemaStore;
                $plain = new Validator(max_errors: 100, stop_at_first_error: false);
                $plain->resolver()?->registerPrefix($base, $folder);
                $document = $store->document($api, $file);
                $reference = new ReferenceValidator($document);
                $annotating = str_contains((string) json_encode($schema), 'unevaluatedProperties');
                $counts[$annotating ? 'annotating' : 'plain']++;
                $counts[$this->tagged($store, $api, $document, $file) ? 'tagged' : 'untagged']++;

                for ($try = 0; $try < self::VALUES; $try++) {
                    $value = $random->value();
                    $original = $plain->validate($value, $base.$file)->isValid();
                    $expected = $reference->accepts($value);
                    $rewritten = $store->validate($api, $file, $value) === null;
                    $counts[$rewritten ? 'accepted' : 'refused']++;
                    $case = json_encode($schema)."\n".json_encode($value);

                    if ($annotating) {
                        $this->assertTrue($rewritten === $expected || $rewritten === $original, $case);
                    } else {
                        $this->assertSame($expected, $original, "The reference is wrong.\n$case");
                        $this->assertSame($expected, $rewritten, $case);
                    }
                }
            }
        } finally {
            array_map(unlink(...), glob("$folder/*") ?: []);
            rmdir($folder);
        }

        // Without enough of each the test would prove little.
        foreach (['accepted' => 3000, 'refused' => 3000, 'tagged' => 200, 'untagged' => 50, 'annotating' => 100, 'plain' => 100] as $kind => $least) {
            $this->assertGreaterThan($least, $counts[$kind], $kind.' '.json_encode($counts));
        }
    }

    /** Whether any union of the file is taken as tagged. */
    private function tagged(SchemaStore $store, Api $api, mixed $node, string $file): bool
    {
        if ($node instanceof \stdClass) {
            foreach (['anyOf', 'oneOf'] as $keyword) {
                if (isset($node->{$keyword}) && $store->taggedUnion($api, $node, $keyword, $file) !== null) {
                    return true;
                }
            }
        }

        foreach ($node instanceof \stdClass || is_array($node) ? (array) $node : [] as $child) {
            if ($this->tagged($store, $api, $child, $file)) {
                return true;
            }
        }

        return false;
    }
}
