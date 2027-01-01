<?php

namespace App\Banking;

use App\Models\BankImportRow;

/** Compares what the bank wrote on a line with the words of a rule. */
final class BankText
{
    /** @return list<string> lower-case, without punctuation */
    public static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** A rule's text as it is stored and compared: its words once each, in one order. */
    public static function key(string $text): string
    {
        $words = array_unique(self::words($text));
        sort($words, SORT_STRING);

        return implode(' ', $words);
    }

    /**
     * Whether the line has every word of $key. Banks glue codes to names
     * ("SPOTIFYP1234"), so a word counts when one of the line's begins with
     * it; very short ones must be the whole word.
     */
    public static function has(BankImportRow $row, string $key): bool
    {
        $line = self::words($row->counterparty_name.' '.$row->description);
        foreach (self::words($key) as $word) {
            $found = mb_strlen($word) < 3
                ? in_array($word, $line, true)
                : array_any($line, fn (string $w) => str_starts_with($w, $word));
            if (! $found) {
                return false;
            }
        }

        return $key !== '';
    }

    /** Whether the line seems to name $name: by its first word that isn't said of anyone. */
    public static function names(BankImportRow $row, string $name): bool
    {
        $telling = array_find(self::words($name), fn (string $w) => mb_strlen($w) >= 3 && ! self::isGeneric($w));

        return $telling !== null && self::has($row, $telling);
    }

    /** A word banks and companies use for anyone, or a number. */
    public static function isGeneric(string $word): bool
    {
        return ! preg_match('/\p{L}/u', $word) || in_array($word, CategorySuggestions::GENERIC, true)
            || in_array($word, ['gmbh', 'ltd', 'limited', 'inc', 'llc', 'corp', 'company', 'group', 'lda', 'тов', 'фоп', 'ооо', 'ип'], true);
    }

    /** Words match by how they begin, so "car" is on every "CARD" line. */
    public static function startsGeneric(string $word): bool
    {
        return self::isGeneric($word) || array_any(CategorySuggestions::GENERIC, fn (string $g) => str_starts_with($g, $word));
    }
}
