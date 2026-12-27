<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A layout that works on Windows can fail on Linux, where the case of a name matters. These tests
 * compare with the names the directories really hold.
 */
final class GeneratedLayoutTest extends TestCase
{
    private const ROOT = __DIR__.'/../Fixtures/Generated';

    public function test_every_class_is_at_the_path_of_its_name_with_the_exact_case(): void
    {
        foreach ($this->paths() as $path) {
            if (! str_ends_with($path, '.php') || str_starts_with($path, 'routes/')) {
                continue;
            }

            $code = (string) file_get_contents(self::ROOT.'/'.$path);
            preg_match('/^namespace (.+);$/m', $code, $namespace);
            preg_match('/^(?:final |abstract |readonly )*(?:class|interface|enum|trait) (\w+)/m', $code, $class);

            $name = ($namespace[1] ?? '').'\\'.($class[1] ?? '');
            $prefix = 'Padosoft\\OpenApi\\Tests\\Fixtures\\Generated\\';
            $this->assertStringStartsWith($prefix, $name, $path);
            $this->assertSame(str_replace('\\', '/', substr($name, strlen($prefix))).'.php', $path);
        }
    }

    public function test_no_two_paths_differ_only_by_case(): void
    {
        $seen = [];

        foreach ($this->paths() as $path) {
            $lower = strtolower($path);
            $this->assertArrayNotHasKey($lower, $seen, "$path and ".($seen[$lower] ?? ''));
            $seen[$lower] = $path;
        }
    }

    public function test_the_manifest_names_the_files_as_they_are(): void
    {
        /** @var array{files: list<string>} $manifest */
        $manifest = json_decode((string) file_get_contents(self::ROOT.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $files = array_values(array_filter($this->paths(), fn (string $path): bool => is_file(self::ROOT.'/'.$path) && $path !== 'manifest.json'));
        sort($files, SORT_STRING);

        $this->assertSame($files, $manifest['files']);
    }

    public function test_classes_and_schemas_have_their_own_folders(): void
    {
        foreach ($this->paths() as $path) {
            if (str_ends_with($path, '.json') && $path !== 'manifest.json') {
                $this->assertStringStartsWith('json-schemas/', $path);
            }
        }

        $this->assertContains('Schemas/Book.php', $this->paths());
    }

    /** @return list<string> Every file and folder, relative, with the case the disk has. */
    private function paths(): array
    {
        $root = (string) realpath(self::ROOT);
        $paths = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo) {
                $paths[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }

        return $paths;
    }
}
