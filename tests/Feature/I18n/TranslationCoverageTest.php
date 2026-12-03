<?php

namespace Tests\Feature\I18n;

use App\Support\Locales;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Every literal UI string must be translated into every supported language
 * (config/onse.php locales), so a missing key fails CI instead of silently
 * showing English; translations must keep their :placeholders.
 */
class TranslationCoverageTest extends TestCase
{
    /** @var array<string, array<string, string>> translations by locale (English is the key) */
    private array $catalogues = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (Locales::supported() as $locale) {
            if ($locale !== 'en') {
                $this->catalogues[$locale] = json_decode(File::get(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            }
        }
    }

    public function test_every_language_has_a_catalogue(): void
    {
        $this->assertSame(['pt', 'ru', 'uk'], collect(array_keys($this->catalogues))->sort()->values()->all());
    }

    public function test_translations_keep_their_placeholders(): void
    {
        $broken = [];
        foreach ($this->catalogues as $locale => $catalogue) {
            foreach ($catalogue as $key => $value) {
                preg_match_all('/:([a-z_]+)/i', (string) $key, $m);
                foreach (array_unique($m[1]) as $placeholder) {
                    if (! str_contains((string) $value, ':'.$placeholder)) {
                        $broken[] = "{$locale}: \"{$key}\" lost :{$placeholder}";
                    }
                }
                if (trim((string) $value) === '') {
                    $broken[] = "{$locale}: \"{$key}\" is empty";
                }
            }
        }

        $this->assertSame([], $broken, implode("\n", $broken));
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
        $this->assertNotEmpty($keys, 'scanner found no strings');

        foreach ($this->catalogues as $locale => $catalogue) {
            $missing = array_values(array_filter($keys, fn (string $k) => ! array_key_exists($k, $catalogue)));
            $this->assertSame([], $missing, "Missing in lang/{$locale}.json:\n".implode("\n", $missing));
        }
    }

    private function isGenerated(SplFileInfo $file): bool
    {
        return (bool) preg_match('#/js/(routes|actions|wayfinder)/#', $file->getPathname());
    }
}
