<?php

namespace App\Ledger\Imports;

use App\Ledger\LedgerException;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * Stops the same payment from being booked twice when an assistant is told
 * about it again or a spreadsheet is sent a second time: an entry (draft or
 * posted, not reversed) on the same day, money account, direction and amount
 * counts as the same payment unless the caller says it is a separate one.
 */
final class DuplicateGuard
{
    public static function check(MoneyAccount $account, string $date, mixed $amount, bool $moneyOut): void
    {
        if (($existing = self::find($account, $date, $amount, $moneyOut)) !== null) {
            throw new LedgerException(__('Looks like :number from :date (same account, amount and day) is already this payment. Mark it allow_duplicate if it is a separate one.', [
                'number' => $existing->number ?? '#'.$existing->id, 'date' => $date,
            ]), 'duplicate');
        }
    }

    public static function find(MoneyAccount $account, string $date, mixed $amount, bool $moneyOut): ?JournalEntry
    {
        try {
            $wanted = BigDecimal::of(str_replace([',', ' '], ['.', ''], trim((string) (is_scalar($amount) ? $amount : ''))))->abs();
        } catch (MathException) {
            return null;
        }

        $lines = JournalLine::query()->with('entry')
            ->where('gl_account_id', $account->gl_account_id)
            ->where($moneyOut ? 'credit' : 'debit', '>', 0)
            ->whereHas('entry', fn ($q) => $q->where('entity_id', $account->entity_id)->whereDate('date', $date)
                ->whereNull('reversal_of_id')->whereDoesntHave('reversedBy'))
            ->get();

        foreach ($lines as $line) {
            if (BigDecimal::of((string) $line->amount)->abs()->isEqualTo($wanted)) {
                return $line->entry;
            }
        }

        return null;
    }
}
