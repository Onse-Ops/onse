<?php

namespace Tests\Feature\I18n;

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Every literal UI string must have a Ukrainian translation, so a missing
 * key fails CI instead of silently showing English.
 */
class TranslationCoverageTest extends TestCase
{
    /** @var array<string, string> */
    private array $uk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->uk = json_decode(File::get(lang_path('uk.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_frontend_strings_are_translated(): void
    {
        $keys = [];

        foreach (File::allFiles(resource_path('js')) as $file) {
            if ($this->isGenerated($file) || ! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
                continue;
            }

            $source = $file->getContents();
            // t('…') — the formatter may put the literal on the next line.
            preg_match_all('/\bt\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $source, $calls);
            $keys = [...$keys, ...$calls[2]];

            // Static page layout titles/descriptions, translated at render time.
            if (str_contains($file->getPathname(), '/pages/')) {
                preg_match_all('/\b(?:title|description):\s*([\'"])((?:\\\\.|(?!\1).)*)\1/', $source, $layout);
                $keys = [...$keys, ...$layout[2]];
            }
        }

        $this->assertMissing($keys);
    }

    public function test_backend_strings_are_translated(): void
    {
        $keys = [];

        foreach (File::allFiles(app_path()) as $file) {
            preg_match_all("/__\(\s*'((?:\\\\.|[^'])*)'/", $file->getContents(), $calls);
            $keys = [...$keys, ...$calls[1]];
        }

        $this->assertMissing($keys);
    }

    /** @param list<string> $keys */
    private function assertMissing(array $keys): void
    {
        $keys = array_unique(array_filter(array_map(fn (string $k) => stripslashes($k), $keys), fn (string $k) => $k !== ''));
        $missing = array_values(array_filter($keys, fn (string $k) => ! array_key_exists($k, $this->uk)));

        $this->assertNotEmpty($keys, 'scanner found no strings');
        $this->assertSame([], $missing, "Missing in lang/uk.json:\n".implode("\n", $missing));
    }

    private function isGenerated(SplFileInfo $file): bool
    {
        return (bool) preg_match('#/js/(routes|actions|wayfinder)/#', $file->getPathname());
    }
}
