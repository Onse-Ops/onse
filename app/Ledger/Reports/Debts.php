<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is owed on a day, both ways, by whom: people who paid company costs
 * from their own wallet or card, unpaid salaries per person, suppliers,
 * taxes, loans; and what others owe us (receivables, people who were paid
 * too much, loans given). Balances are valued at that day's rate, from the
 * currency they are held in when there is one (a USDT wallet stays USDT).
 * Between our own companies the amounts cancel out in the holding: shown
 * apart and not in the totals of a consolidated view.
 */
final class Debts
{
    /** Asset accounts that are claims on someone (with their subaccounts). */
    private const RECEIVABLE_CODES = ['1300', '1350', '1600'];

    public function __construct(private readonly LedgerTotals $totals, private readonly ExchangeRates $rates) {}

    /** @return array<string, mixed> */
    public function build(ReportScope $scope, CarbonImmutable $asOf): array
    {
        $ids = $scope->ids();
        $accounts = $this->totals->accounts($ids);
        $missing = [];

        $lines = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->leftJoin('counterparties as c', 'c.id', '=', 'l.counterparty_id')
            ->leftJoin('persons as p', 'p.id', '=', 'l.person_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereIn('e.entity_id', $ids)
            ->whereDate('e.date', '<=', $asOf->toDateString())
            ->whereIn('l.gl_account_id', $accounts->filter(fn ($a) => $this->side($a, $accounts) !== null)->keys())
            ->groupBy('l.gl_account_id', 'l.currency_code', 'c.name', 'p.preferred_name', 'p.legal_name')
            ->selectRaw('l.gl_account_id, l.currency_code, c.name as counterparty, p.preferred_name, p.legal_name,
                sum(l.debit) as debit, sum(l.credit) as credit,
                sum(case when l.credit > 0 then l.amount else 0 end) - sum(case when l.debit > 0 then l.amount else 0 end) as native')
            ->get();

        // One row per account and who; the currency it is held in when it is a single one.
        $rows = [];
        foreach ($lines as $l) {
            $account = $accounts[(int) $l->gl_account_id];
            $who = $account->moneyType === 'personal'
                ? ($account->person ?: $account->moneyName)
                : ($l->preferred_name ?: $l->legal_name ?: $l->counterparty);
            $k = $account->id.'|'.($who ?? '');
            $rows[$k] ??= ['account' => $account, 'who' => $who, 'functional' => BigDecimal::zero(), 'native' => []];
            $rows[$k]['functional'] = $rows[$k]['functional']->plus(BigDecimal::of((string) $l->credit)->minus(BigDecimal::of((string) $l->debit)));
            $rows[$k]['native'][$l->currency_code] = ($rows[$k]['native'][$l->currency_code] ?? BigDecimal::zero())->plus(BigDecimal::of((string) $l->native));
        }

        $currencies = $scope->entities->pluck('functional_currency', 'id');
        $codes = $scope->entities->pluck('code', 'id');
        $sections = ['owe' => [], 'owed' => [], 'intercompany' => []];
        $totals = ['owe' => BigDecimal::zero(), 'owed' => BigDecimal::zero(), 'intercompany' => BigDecimal::zero()];
        $complete = true;

        foreach ($rows as $r) {
            $account = $r['account'];
            $side = $this->side($account, $accounts);
            $functionalCurrency = (string) $currencies[$account->entityId];
            // What we owe reads positive; so do claims (intercompany: positive = they owe us).
            $sign = $side === 'owe' ? 1 : -1;
            $functional = $r['functional']->multipliedBy($sign);
            $natives = array_filter($r['native'], fn (BigDecimal $v) => ! $v->isZero());
            $held = count($natives) === 1 ? (string) array_key_first($natives) : null;
            $native = $held !== null ? $natives[$held]->multipliedBy($sign) : null;

            if (Money::round($functional, $functionalCurrency)->isZero() && ($native === null || Money::round($native, (string) $held)->isZero())) {
                continue;
            }

            // Value at the day's rate, from the currency it is held in.
            try {
                $value = $held !== null
                    ? $this->rates->convert($native, $held, $scope->currency, $asOf)
                    : $this->rates->convert($functional, $functionalCurrency, $scope->currency, $asOf);
            } catch (MissingRateException) {
                $value = null;
                $complete = false;
                $missing[] = ($held ?? $functionalCurrency)."/{$scope->currency} {$asOf->toDateString()}";
            }

            $group = $accounts[$account->path[min(1, count($account->path) - 1)]];
            $sections[$side][$group->code][] = [
                'account' => $account->code.' · '.$account->name,
                'who' => $r['who'],
                'entity' => $codes[$account->entityId] ?? '',
                'entityId' => $account->entityId,
                'accountId' => $account->id,
                'currency' => $held,
                'native' => $native !== null && $held !== $scope->currency ? Money::str(Money::round($native, $held)) : null,
                'value' => $value !== null ? Money::str($value) : null,
                '_group' => $group,
            ];
            if ($value !== null) {
                $totals[$side] = $totals[$side]->plus($value);
            }
        }

        $out = [];
        foreach ($sections as $side => $groups) {
            ksort($groups);
            $out[$side] = array_values(array_map(function (array $items) {
                $group = $items[0]['_group'];
                usort($items, fn ($a, $b) => BigDecimal::of($b['value'] ?? '0')->abs()->compareTo(BigDecimal::of($a['value'] ?? '0')->abs()));
                $total = array_reduce($items, fn (BigDecimal $s, $i) => $s->plus($i['value'] ?? '0'), BigDecimal::zero());

                return [
                    'code' => $group->code,
                    'name' => $group->name,
                    'total' => Money::str($total),
                    'items' => array_map(function ($i) {
                        unset($i['_group']);

                        return $i;
                    }, $items),
                ];
            }, $groups));
        }

        // Within one entity, what other group companies owe is a real claim; across the holding it cancels out.
        $owe = $totals['owe'];
        $owed = $totals['owed'];
        if (! $scope->consolidated) {
            $owed = $owed->plus($totals['intercompany']->isPositive() ? $totals['intercompany'] : BigDecimal::zero());
            $owe = $owe->plus($totals['intercompany']->isNegative() ? $totals['intercompany']->negated() : BigDecimal::zero());
        }

        return [
            'currency' => $scope->currency,
            'sections' => $out,
            'owe' => Money::str($owe),
            'owed' => Money::str($owed),
            'net' => Money::str($owed->minus($owe)),
            'intercompany' => Money::str($totals['intercompany']),
            'complete' => $complete,
            'missingRates' => array_values(array_unique($missing)),
        ];
    }

    /**
     * owe: we owe it (liabilities, personal accounts); owed: someone owes us;
     * intercompany: between our own companies; null: not a debt.
     *
     * @param  Collection<int, ChartAccount>  $accounts
     */
    private function side(ChartAccount $account, Collection $accounts): ?string
    {
        if ($account->moneyType !== null) {
            return $account->moneyType === 'personal' ? 'owe' : null;
        }
        if ($account->ic) {
            return in_array($account->type, ['asset', 'liability'], true) ? 'intercompany' : null;
        }

        return match ($account->type) {
            'liability' => 'owe',
            'asset' => $account->under(self::RECEIVABLE_CODES, $accounts) ? 'owed' : null,
            default => null,
        };
    }
}
