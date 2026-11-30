<?php

namespace App\Support;

final class Locales
{
    /** @return list<string> */
    public static function supported(): array
    {
        return array_values(array_filter(array_keys((array) config('onse.locales')), 'is_string'));
    }
}
