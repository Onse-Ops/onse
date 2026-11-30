<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * JSON translation strings for the frontend. Keys are the English source
 * strings, so English needs no file and an untranslated key falls back to it.
 */
final class Translations
{
    /** @return array<string, string> */
    public static function forLocale(string $locale): array
    {
        if ($locale === 'en') {
            return [];
        }

        $path = lang_path($locale.'.json');

        if (! File::exists($path)) {
            return [];
        }

        /** @var array<string, string> */
        return json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
