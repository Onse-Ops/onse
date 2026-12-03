<?php

namespace App\Payroll;

use App\Enums\EngagementStatus;
use App\Enums\MoneyAccountType;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\Wallet;
use App\People\PayoutNetworks;

/**
 * How a company can pay people, read from what it already has: its active
 * bank and payment-provider accounts (by currency) and its active wallets
 * (by network, with their tokens). No separate configuration to keep in sync.
 */
final class PaymentMethods
{
    /** Money account types a salary can be paid from by bank transfer. */
    private const BANK_TYPES = [MoneyAccountType::Bank, MoneyAccountType::PaymentProvider];

    /**
     * @param  list<int>  $entityIds
     * @return array<int, array{banks: list<array{name: string, institution: string|null, currency: string}>, networks: list<array{key: string, name: string, tokens: list<string>}>}>
     */
    public function forEntities(array $entityIds): array
    {
        $banks = [];
        MoneyAccount::query()->active()->whereIn('entity_id', $entityIds)->whereIn('type', self::BANK_TYPES)
            ->orderBy('currency_code')->orderBy('name')->get(['entity_id', 'name', 'institution', 'currency_code'])
            ->each(function (MoneyAccount $m) use (&$banks) {
                $banks[$m->entity_id][] = ['name' => $m->name, 'institution' => $m->institution, 'currency' => $m->currency_code];
            });

        $networks = [];
        $wallets = Wallet::query()->where('is_active', true)->whereIn('entity_id', $entityIds)->with('tokens:id,wallet_id,token,currency_code')->orderBy('chain')->get(['id', 'entity_id', 'chain']);
        foreach ($wallets as $wallet) {
            $tokens = $networks[$wallet->entity_id][$wallet->chain]['tokens'] ?? [];
            foreach ($wallet->tokens as $token) {
                if (! $token->isNative() && ! in_array($token->currency_code, $tokens, true)) {
                    $tokens[] = $token->currency_code;
                }
            }
            sort($tokens);
            $networks[$wallet->entity_id][$wallet->chain] = ['key' => $wallet->chain, 'name' => (string) config("crypto.chains.{$wallet->chain}.name", $wallet->chain), 'tokens' => $tokens];
        }

        $out = [];
        foreach ($entityIds as $id) {
            $out[$id] = ['banks' => $banks[$id] ?? [], 'networks' => array_values($networks[$id] ?? [])];
        }

        return $out;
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
            ->distinct()->pluck('entity_id')->map(fn ($id) => (int) $id)->all());

        if ($entityIds === []) {
            return ['networks' => PayoutNetworks::KEYS, 'bank' => true];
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
            $address = $details['crypto_address'] ?? null;
            $network = PayoutNetworks::key($details['crypto_network'] ?? null);
            if (blank($address)) {
                return __('No approved crypto address.');
            }
            if (blank($network)) {
                return __('The crypto address has no network.');
            }
            if (! in_array($network, array_column($methods['networks'], 'key'), true)) {
                return __('The company has no active :network wallet to pay to this address.', ['network' => config("crypto.chains.{$network}.name", $network)]);
            }

            return null;
        }

        if (blank($details['iban'] ?? null)) {
            return __('No approved IBAN.');
        }
        if (! in_array($currency, array_column($methods['banks'], 'currency'), true)) {
            return __('The company has no bank account in :currency.', ['currency' => $currency]);
        }

        return null;
    }
}
