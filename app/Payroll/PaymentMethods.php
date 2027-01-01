<?php

namespace App\Payroll;

use App\Enums\EngagementStatus;
use App\Enums\MoneyAccountType;
use App\Ledger\LedgerException;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\Wallet;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\PayoutNetworks;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How a company can pay people: the active bank and payment-provider accounts
 * (by currency) and active wallets (by network, with their tokens) the finance
 * team has ticked for payroll (`pays_payroll`). Old or internal accounts stay
 * out of the people's payout options.
 */
final class PaymentMethods
{
    /** Money account types a salary can be paid from by bank transfer. */
    private const BANK_TYPES = [MoneyAccountType::Bank, MoneyAccountType::PaymentProvider];

    /**
     * @param  list<int>  $entityIds
     * @return array<int, array{banks: list<array{name: string, institution: string|null, currency: string, default: bool}>, networks: list<array{key: string, name: string, tokens: list<string>, defaultWallet: string|null}>}>
     */
    public function forEntities(array $entityIds): array
    {
        $banks = [];
        MoneyAccount::query()->active()->where('pays_payroll', true)->whereIn('entity_id', $entityIds)->whereIn('type', self::BANK_TYPES)
            ->orderBy('currency_code')->orderBy('name')->get(['entity_id', 'name', 'institution', 'currency_code', 'payroll_default'])
            ->each(function (MoneyAccount $m) use (&$banks) {
                $banks[$m->entity_id][] = ['name' => $m->name, 'institution' => $m->institution, 'currency' => $m->currency_code, 'default' => $m->payroll_default];
            });

        $networks = [];
        $wallets = ! Modules::on(Module::Crypto) ? [] : Wallet::query()->where('is_active', true)->where('pays_payroll', true)->whereIn('entity_id', $entityIds)->with('tokens:id,wallet_id,token,currency_code')->orderBy('chain')->get(['id', 'entity_id', 'chain', 'label', 'payroll_default']);
        foreach ($wallets as $wallet) {
            $tokens = $networks[$wallet->entity_id][$wallet->chain]['tokens'] ?? [];
            foreach ($wallet->tokens as $token) {
                if (! $token->isNative() && ! in_array($token->currency_code, $tokens, true)) {
                    $tokens[] = $token->currency_code;
                }
            }
            sort($tokens);
            $default = $wallet->payroll_default ? $wallet->label : ($networks[$wallet->entity_id][$wallet->chain]['defaultWallet'] ?? null);
            $networks[$wallet->entity_id][$wallet->chain] = ['key' => $wallet->chain, 'name' => (string) config("crypto.chains.{$wallet->chain}.name", $wallet->chain), 'tokens' => $tokens, 'defaultWallet' => $default];
        }

        $out = [];
        foreach ($entityIds as $id) {
            $out[$id] = ['banks' => $banks[$id] ?? [], 'networks' => array_values($networks[$id] ?? [])];
        }

        return $out;
    }

    /**
     * Everything the company could pay people from, ticked or not: for the
     * finance team to choose.
     *
     * @return array{accounts: list<array{id: int, name: string, institution: string|null, currency: string, selected: bool, default: bool}>, wallets: list<array{id: int, label: string, chain: string, network: string, tokens: list<string>, selected: bool, default: bool}>}
     */
    public function choices(int $entityId): array
    {
        $accounts = [];
        $rows = MoneyAccount::query()->active()->where('entity_id', $entityId)->whereIn('type', self::BANK_TYPES)
            ->orderBy('currency_code')->orderBy('name')->get(['id', 'name', 'institution', 'currency_code', 'pays_payroll', 'payroll_default']);
        foreach ($rows as $m) {
            $accounts[] = ['id' => (int) $m->id, 'name' => $m->name, 'institution' => $m->institution, 'currency' => $m->currency_code, 'selected' => (bool) $m->pays_payroll, 'default' => $m->payroll_default];
        }

        $wallets = [];
        $rows = ! Modules::on(Module::Crypto) ? [] : Wallet::query()->where('is_active', true)->where('entity_id', $entityId)->with('tokens:id,wallet_id,token,currency_code')
            ->orderBy('chain')->orderBy('label')->get(['id', 'chain', 'label', 'pays_payroll', 'payroll_default']);
        foreach ($rows as $w) {
            $tokens = [];
            foreach ($w->tokens as $token) {
                if (! $token->isNative() && ! in_array($token->currency_code, $tokens, true)) {
                    $tokens[] = $token->currency_code;
                }
            }
            sort($tokens);
            $wallets[] = ['id' => (int) $w->id, 'label' => $w->label, 'chain' => $w->chain, 'network' => (string) config("crypto.chains.{$w->chain}.name", $w->chain), 'tokens' => $tokens, 'selected' => (bool) $w->pays_payroll, 'default' => $w->payroll_default];
        }

        return ['accounts' => $accounts, 'wallets' => $wallets];
    }

    /**
     * Tick exactly these accounts and wallets of the company for payroll, and
     * the defaults among them: payroll suggests a default first (one bank
     * account per currency, one wallet per network).
     *
     * @param  array<int>  $accountIds
     * @param  array<int>  $walletIds
     * @param  array<int>  $defaultAccountIds
     * @param  array<int>  $defaultWalletIds
     *
     * @throws LedgerException
     */
    public function choose(int $entityId, array $accountIds, array $walletIds, array $defaultAccountIds = [], array $defaultWalletIds = []): void
    {
        DB::transaction(function () use ($entityId, $accountIds, $walletIds, $defaultAccountIds, $defaultWalletIds) {
            $accounts = MoneyAccount::query()->where('entity_id', $entityId)->whereIn('type', self::BANK_TYPES)->get();
            // While wallets are off they aren't offered: their ticks stay as they are.
            $wallets = ! Modules::on(Module::Crypto) ? new Collection : Wallet::query()->where('entity_id', $entityId)->get();

            $defaults = $accounts->filter(fn (MoneyAccount $m) => in_array((int) $m->id, $defaultAccountIds, true));
            if ($defaults->contains(fn (MoneyAccount $m) => ! in_array((int) $m->id, $accountIds, true))) {
                throw new LedgerException(__('A default account must also be ticked for payroll.'), 'default_accounts');
            }
            if ($defaults->countBy('currency_code')->contains(fn (int $n) => $n > 1)) {
                throw new LedgerException(__('Choose one default bank account per currency.'), 'default_accounts');
            }
            $defaultWallets = $wallets->filter(fn (Wallet $w) => in_array((int) $w->id, $defaultWalletIds, true));
            if ($defaultWallets->contains(fn (Wallet $w) => ! in_array((int) $w->id, $walletIds, true))) {
                throw new LedgerException(__('A default wallet must also be ticked for payroll.'), 'default_wallets');
            }
            if ($defaultWallets->countBy('chain')->contains(fn (int $n) => $n > 1)) {
                throw new LedgerException(__('Choose one default wallet per network.'), 'default_wallets');
            }

            // One model at a time, so each change lands in the activity log.
            $accounts->each(function (MoneyAccount $m) use ($accountIds, $defaultAccountIds) {
                $pays = in_array((int) $m->id, $accountIds, true) && $m->archived_at === null;
                $m->update(['pays_payroll' => $pays, 'payroll_default' => $pays && in_array((int) $m->id, $defaultAccountIds, true)]);
            });
            $wallets->each(function (Wallet $w) use ($walletIds, $defaultWalletIds) {
                $pays = in_array((int) $w->id, $walletIds, true) && $w->is_active;
                $w->update(['pays_payroll' => $pays, 'payroll_default' => $pays && in_array((int) $w->id, $defaultWalletIds, true)]);
            });
        });
    }

    /**
     * What the person may choose as payout: the networks (among those we
     * support) and whether a bank account, across the companies they work
     * for. Nobody engaged yet: everything, as nothing narrows it down.
     *
     * @return array{networks: list<string>, bank: bool}
     */
    public function forPerson(Person $person): array
    {
        $entityIds = array_values($person->engagements()
            ->whereIn('status', [EngagementStatus::Onboarding, EngagementStatus::Active, EngagementStatus::Notice])
            ->pluck('entity_id')->map(fn ($id) => (int) $id)->unique()->all());

        if ($entityIds === []) {
            return ['networks' => Modules::on(Module::Crypto) ? PayoutNetworks::KEYS : [], 'bank' => true];
        }

        $methods = $this->forEntities($entityIds);
        $chains = collect($methods)->flatMap(fn (array $m) => array_column($m['networks'], 'key'))->unique()->all();

        return [
            'networks' => array_values(array_filter(PayoutNetworks::KEYS, fn (string $k) => in_array($k, $chains, true))),
            'bank' => collect($methods)->contains(fn (array $m) => $m['banks'] !== []),
        ];
    }

    /**
     * Why this company can't pay the person the way the line says, or null.
     *
     * @param  array{banks: list<array{currency: string}>, networks: list<array{key: string}>}  $methods  of the paying entity
     * @param  array<string, string|null>|null  $details  the person's approved payout details
     */
    public static function problem(string $method, string $currency, array $methods, ?array $details): ?string
    {
        if ($method === 'crypto') {
            if (! Modules::on(Module::Crypto)) {
                return __('Crypto wallets are turned off.');
            }
            $address = $details['crypto_address'] ?? null;
            $network = PayoutNetworks::key($details['crypto_network'] ?? null);
            if (blank($address)) {
                return __('No approved crypto address.');
            }
            if (blank($network)) {
                return __('The crypto address has no network.');
            }
            if (! in_array($network, array_column($methods['networks'], 'key'), true)) {
                return __('The company has no :network wallet chosen for payroll to pay to this address.', ['network' => config("crypto.chains.{$network}.name", $network)]);
            }

            return null;
        }

        if (blank($details['iban'] ?? null)) {
            return __('No approved IBAN.');
        }
        if (! in_array($currency, array_column($methods['banks'], 'currency'), true)) {
            return __('The company has no bank account in :currency chosen for payroll.', ['currency' => $currency]);
        }

        return null;
    }
}
