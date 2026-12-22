<?php

namespace App\Commitments;

use App\Models\BankImportRow;
use App\Models\WalletToken;
use Carbon\CarbonImmutable;

/**
 * How far an account's data reaches: a wallet to its last sync, a bank
 * account to its newest imported line. An import doesn't say what period it
 * covers, so a quiet week looks like missing data rather than the other way
 * round: we never claim to have looked when we haven't. Lines dated ahead
 * (scheduled payments, value dates) say nothing about the days before them.
 */
final class AccountData
{
    /**
     * @param  array<int>  $moneyAccountIds
     * @return array<int, CarbonImmutable> last day covered, by money account id; missing = no data at all
     */
    public static function until(array $moneyAccountIds): array
    {
        $out = [];
        BankImportRow::query()->whereIn('money_account_id', $moneyAccountIds)
            ->whereDate('date', '<=', CarbonImmutable::today()->toDateString())
            ->groupBy('money_account_id')->selectRaw('money_account_id, max(date) as last_date')->toBase()->get()
            ->each(function (object $r) use (&$out) {
                $out[(int) $r->money_account_id] = CarbonImmutable::parse((string) $r->last_date)->startOfDay();
            });
        WalletToken::query()->with('wallet:id,last_synced_at')->whereIn('money_account_id', $moneyAccountIds)->get()
            ->each(function (WalletToken $t) use (&$out) {
                $synced = $t->wallet->last_synced_at?->startOfDay();
                if ($synced !== null && (! isset($out[$t->money_account_id]) || $synced->greaterThan($out[$t->money_account_id]))) {
                    $out[$t->money_account_id] = CarbonImmutable::parse($synced);
                }
            });

        return $out;
    }
}
