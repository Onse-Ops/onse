<?php

namespace App\Payroll;

use App\Enums\MoneyAccountType;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\Currency;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\WalletToken;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\PayoutNetworks;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Preparing payday: which account pays each person, and how much to send in
 * that account's currency at today's rate. Pay is owed in the line's currency
 * (e.g. EUR); a USDT wallet pays it as EUR × rate. The plan only suggests —
 * the payment records what was actually sent.
 */
final class PayoutPlan
{
    public function __construct(private ExchangeRates $rates) {}

    /**
     * The entity's open accounts that can pay people, with the network of a
     * crypto account's wallet.
     *
     * @return Collection<int, array{id: int, name: string, currency: string, crypto: bool, perPerson: bool, network: string|null, paysPayroll: bool, default: bool, sendDecimals: int}>
     */
    public function accounts(PayrollRun $run): Collection
    {
        $accounts = MoneyAccount::query()->where('entity_id', $run->entity_id)->whereNull('archived_at')->orderBy('name')
            ->get(['id', 'name', 'currency_code', 'type', 'pays_payroll', 'payroll_default']);
        $wallets = WalletToken::query()->whereIn('money_account_id', $accounts->pluck('id'))->with('wallet:id,chain,pays_payroll,payroll_default,is_active')->get()
            ->keyBy('money_account_id');
        $kinds = Currency::query()->whereIn('code', $accounts->pluck('currency_code')->unique())->get(['code', 'kind', 'decimals'])->keyBy('code');

        // While wallets are off none is suggested; one a person planned stays.
        $walletsOn = Modules::on(Module::Crypto);

        return $accounts->map(function (MoneyAccount $m) use ($wallets, $kinds, $walletsOn) {
            $crypto = $m->type === MoneyAccountType::CryptoWallet;
            $wallet = $wallets->get($m->id)?->wallet;
            $currency = $kinds->get($m->currency_code);
            $decimals = $currency !== null ? $currency->decimals : 2;

            return [
                'id' => $m->id,
                'name' => $m->name,
                'currency' => $m->currency_code,
                'crypto' => $crypto,
                // Coins move one transfer per person, from a wallet or a
                // provider account alike; a bank payment can cover several.
                'perPerson' => $crypto || ($currency !== null && $currency->kind !== 'fiat'),
                'network' => $crypto ? $wallet?->chain : null,
                'paysPayroll' => $crypto ? (bool) ($walletsOn && $wallet?->pays_payroll && $wallet->is_active) : (bool) $m->pays_payroll,
                'default' => $crypto ? (bool) ($walletsOn && $wallet?->payroll_default && $wallet->is_active) : (bool) $m->payroll_default,
                // Amounts people send: cents for money and stablecoins, finer for coins.
                'sendDecimals' => $currency !== null && $currency->kind === 'crypto' ? min($decimals, 8) : min($decimals, 2),
            ];
        })->values();
    }

    /**
     * @param  Collection<int, array{id: int, name: string, currency: string, crypto: bool, perPerson: bool, network: string|null, paysPayroll: bool, default: bool, sendDecimals: int}>  $accounts
     * @return list<string>
     */
    public function currencies(Collection $accounts): array
    {
        return array_values(array_unique(array_column($accounts->all(), 'currency')));
    }

    /**
     * The planned account of a line, else the best guess among the payroll
     * accounts that fit (a wallet on the person's network, or a bank account):
     * the default in the line's currency, then any default (e.g. the default
     * TRON wallet's USDT for a EUR salary), then the line's currency, then any.
     *
     * @param  Collection<int, array{id: int, name: string, currency: string, crypto: bool, perPerson: bool, network: string|null, paysPayroll: bool, default: bool, sendDecimals: int}>  $accounts
     */
    public function accountFor(PayrollLine $line, Collection $accounts): ?int
    {
        if ($line->pay_from_account_id !== null && $accounts->contains('id', $line->pay_from_account_id)) {
            return $line->pay_from_account_id;
        }

        $crypto = $line->payout_method === 'crypto';
        $network = PayoutNetworks::key($line->payoutDetails()['crypto_network'] ?? null);
        $fits = $accounts->filter(fn (array $a) => $a['paysPayroll'] && $a['crypto'] === $crypto && (! $crypto || $network === null || $a['network'] === $network));

        $defaults = $fits->where('default', true);

        return ($defaults->firstWhere('currency', $line->currency_code)
            ?? $defaults->first()
            ?? $fits->firstWhere('currency', $line->currency_code)
            ?? $fits->first())['id'] ?? null;
    }

    /**
     * Units of each account currency per unit of each line currency, today
     * (null when there is no rate yet).
     *
     * @param  list<string>  $from
     * @param  list<string>  $to
     * @return array<string, string|null> keyed "FROM>TO"
     */
    public function quotes(array $from, array $to): array
    {
        $today = CarbonImmutable::today();
        $out = [];
        foreach (array_unique($from) as $f) {
            foreach (array_unique($to) as $t) {
                try {
                    $out["{$f}>{$t}"] = Money::str($this->rates->rate($f, $t, $today)->toScale(12, RoundingMode::HalfUp));
                } catch (MissingRateException) {
                    $out["{$f}>{$t}"] = null;
                }
            }
        }

        return $out;
    }
}
