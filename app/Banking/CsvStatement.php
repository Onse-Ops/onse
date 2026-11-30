<?php

namespace App\Banking;

use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\Currency;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Parses a bank statement CSV with a column mapping:
 *   delimiter, has_header, date (column index), date_format, amount | debit+credit,
 *   description?, reference?, counterparty?, fee?, decimal (',' or '.').
 * A time after the date is ignored; a fee is subtracted from the amount.
 */
final class CsvStatement
{
    /**
     * @param  array<string, mixed>  $mapping
     * @return list<array{date: string, amount: string, description: string|null, reference: string|null, counterparty: string|null}>
     */
    public function parse(string $contents, array $mapping, string $currency): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents; // BOM
        // Many banks still export Windows-1251 (Cyrillic): convert rather than store "?".
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = (string) mb_convert_encoding($contents, 'UTF-8', 'Windows-1251');
        }
        $delimiter = in_array($mapping['delimiter'] ?? ',', [',', ';', "\t", '|'], true) ? (string) $mapping['delimiter'] : ',';
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new LedgerException(__('The file could not be read.'), 'file');
        }
        fwrite($handle, $contents);
        rewind($handle);

        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($line === 1 && ($mapping['has_header'] ?? true)) {
                continue;
            }
            if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= 5000) {
                throw new LedgerException(__('A statement can have at most 5000 lines.'), 'file');
            }
            $get = fn (string $key) => isset($mapping[$key]) && $mapping[$key] !== '' ? trim((string) ($cells[(int) $mapping[$key]] ?? '')) : null;

            $format = (string) ($mapping['date_format'] ?? 'Y-m-d');
            // Bank exports often add the time ("15.11.2026 10:23:45",
            // "2026-11-03T14:22:10Z"): the statement line is booked by day.
            $raw = (string) (preg_replace('/(?<=\d)(?:[ T]+\d{1,2}:\d{2}(?::\d{2}(?:[.,]\d+)?)?\s*(?:Z|[+-]\d{2}:?\d{2}|UTC)?)$/i', '', (string) $get('date')) ?? $get('date'));
            try {
                // "!" resets unparsed fields; formatting back refuses overflow (31.02 → 03.03).
                $date = CarbonImmutable::createFromFormat('!'.$format, $raw);
            } catch (\Throwable) {
                $date = false;
            }
            if ($date === false || $date === null || $date->format($format) !== $raw) {
                throw new LedgerException(__('Line :n: ":value" is not a date in the chosen format.', ['n' => $line, 'value' => (string) $get('date')]), 'mapping');
            }

            $amount = $this->amountOf($get, $mapping, $currency, $line);
            if ($amount->isZero()) {
                continue;
            }

            $rows[] = [
                'date' => $date->toDateString(),
                'amount' => Money::str($amount),
                'description' => $this->clip($get('description'), 500),
                'reference' => $this->clip($get('reference'), 255),
                'counterparty' => $this->clip($get('counterparty'), 255),
            ];
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @param  callable(string): (string|null)  $get
     * @param  array<string, mixed>  $mapping
     */
    private function amountOf(callable $get, array $mapping, string $currency, int $line): BigDecimal
    {
        $parse = function (?string $value) use ($mapping, $currency, $line): BigDecimal {
            if ($value === null || $value === '') {
                return BigDecimal::zero();
            }
            $text = str_replace([' ', "\u{00A0}", "'"], '', $value);
            $negative = false;
            // Accounting formats: (12.50), 12.50-, +12.50.
            if (preg_match('/^\((.*)\)$/', $text, $m)) {
                [$text, $negative] = [$m[1], true];
            }
            if (str_ends_with($text, '-')) {
                [$text, $negative] = [substr($text, 0, -1), true];
            }
            if (str_starts_with($text, '-')) {
                [$text, $negative] = [substr($text, 1), ! $negative];
            }
            $text = ltrim($text, '+');

            // Only the chosen decimal separator counts; the other one is allowed
            // solely as a proper thousands separator (1,234.56 / 1.234,56).
            [$decimal, $thousands] = ($mapping['decimal'] ?? '.') === ',' ? [',', '.'] : ['.', ','];
            [$d, $t] = [preg_quote($decimal, '/'), preg_quote($thousands, '/')];
            $grouped = "/^\\d{1,3}({$t}\\d{3})+({$d}\\d+)?$/";
            if (str_contains($text, $thousands)) {
                if (! preg_match($grouped, $text)) {
                    throw new LedgerException(__('Line :n: ":value" is not an amount.', ['n' => $line, 'value' => $value]), 'mapping');
                }
                $text = str_replace($thousands, '', $text);
            }
            if (! preg_match("/^\\d+({$d}\\d+)?$/", $text)) {
                throw new LedgerException(__('Line :n: ":value" is not an amount.', ['n' => $line, 'value' => $value]), 'mapping');
            }
            $amount = BigDecimal::of(str_replace($decimal, '.', $text));
            if ($amount->getScale() > Currency::decimalsOf($currency)) {
                throw new LedgerException(__(':currency allows at most :n decimals.', ['currency' => $currency, 'n' => Currency::decimalsOf($currency)]), 'mapping');
            }

            return $negative ? $amount->negated() : $amount;
        };

        $amount = filled($mapping['amount'] ?? null)
            ? $parse($get('amount'))
            : $parse($get('credit'))->abs()->minus($parse($get('debit'))->abs());

        // A separate fee column (Revolut "Fee") is money out on top of the amount.
        $amount = $amount->minus($parse($get('fee'))->abs());
        if (Money::overflows($amount)) {
            throw new LedgerException(__('Line :n: ":value" is not an amount.', ['n' => $line, 'value' => (string) $amount]), 'mapping');
        }

        return $amount;
    }

    private function clip(?string $value, int $max): ?string
    {
        return $value === null || $value === '' ? null : mb_substr($value, 0, $max);
    }
}
