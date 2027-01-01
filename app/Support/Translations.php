<?php

namespace App\Support;

use App\Modules\Edition;
use Illuminate\Support\Facades\File;

/**
 * JSON translation strings for the frontend. Keys are the English source
 * strings, so English needs no file and an untranslated key falls back to it.
 * An edition's own wording goes over them, English included; the backend does
 * the same in AppServiceProvider.
 */
final class Translations
{
    /** @return array<string, string> */
    public static function forLocale(string $locale): array
    {
        $wording = Edition::current()->wording();

        return [
            ...($locale === 'en' ? [] : self::read(lang_path($locale.'.json'))),
            ...($wording === null ? [] : self::read("{$wording}/{$locale}.json")),
        ];
    }

    /** @return array<string, string> */
    private static function read(string $path): array
    {
        /** @var array<string, string> */
        return File::exists($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : [];
    }
}
