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
}
