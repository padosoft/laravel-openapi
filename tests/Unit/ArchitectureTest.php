<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Rules about the source files themselves. */
final class ArchitectureTest extends TestCase
{
    public function test_every_file_uses_strict_types(): void
    {
        foreach ($this->files('src', 'config', 'database', 'tests') as $path => $code) {
            $this->assertStringContainsString('declare(strict_types=1);', $code, $path);
        }
    }

    public function test_no_static_property_holds_state(): void
    {
        // A worker serves many requests with one set of classes: nothing may be kept in them.
        foreach ($this->files('src') as $path => $code) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(private|protected|public)\s+static\s+(?!function)[^(]*\$/m', $code, $path);
            $this->assertDoesNotMatchRegularExpression('/^\s+static\s+\$/m', $code, $path);
        }
    }

    /** @return iterable<string, string> */
    private function files(string ...$folders): iterable
    {
        foreach ($folders as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../'.$folder, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                    yield $file->getPathname() => (string) file_get_contents($file->getPathname());
                }
            }
        }
    }
}
