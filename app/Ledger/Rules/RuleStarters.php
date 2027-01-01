<?php

namespace App\Ledger\Rules;

use App\Enums\JournalType;
use App\Ledger\Money;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;

/**
 * Where a new rule can start from: a ready-made one, or an entry recorded by
 * hand. Both only fill the editor in; nothing is saved here.
 */
final class RuleStarters
{
    /**
     * Ready-made rules. Accounts are 'code:NNNN' of the standard chart; the
     * editor picks them in the chosen company and leaves out unknown ones.
     *
     * @return list<array{key: string, name: string, description: string, definition: array<string, mixed>}>
     */
    public static function readyMade(): array
    {
        $account = self::field('account', __('Account'), 'account');

        return [
            [
                'key' => 'loan', 'name' => __('Loan repayment'), 'description' => __('One payment that covers the loan and its interest.'),
                'definition' => ['description' => '', 'fields' => [
                    self::field('account', __('Paid from'), 'account'),
                    self::field('total', __('Amount paid'), 'amount', '@account'),
                    self::field('interest', __('Of it, interest'), 'amount', '@account', false),
                ], 'lines' => [
                    self::line('debit', 'code:2500', 'total - interest'),
                    self::line('debit', 'code:7300', 'interest'),
                    self::line('credit', '@account', 'total'),
                ]],
            ],
            [
                'key' => 'exchange', 'name' => __('Currency exchange with a fee'), 'description' => __('Money moves between two of our accounts in different currencies. The difference to the day’s rate goes to exchange gains and losses.'),
                'definition' => ['description' => '', 'fields' => [
                    self::field('from', __('From account'), 'account'),
                    self::field('to', __('To account'), 'account'),
                    self::field('sold', __('Taken from the account'), 'amount', '@from'),
                    self::field('fee', __('Of it, fee'), 'amount', '@from', false),
                    self::field('bought', __('Received'), 'amount', '@to'),
                ], 'lines' => [
                    self::line('debit', '@to', 'bought'),
                    self::line('debit', 'code:6800', 'fee'),
                    self::line('credit', '@from', 'sold'),
                    self::line('balance', 'code:7100', ''),
                ]],
            ],
            [
                'key' => 'payout', 'name' => __('Payment provider payout'), 'description' => __('Sales paid out by a provider such as Stripe, less its fees.'),
                'definition' => ['description' => '', 'fields' => [
                    [...$account, 'label' => __('Received on')],
                    self::field('sales', __('Sales before fees'), 'amount', '@account'),
                    self::field('fees', __('Fees kept by the provider'), 'amount', '@account', false),
                ], 'lines' => [
                    self::line('debit', '@account', 'sales - fees'),
                    self::line('debit', 'code:6800', 'fees'),
                    self::line('credit', 'code:4100', 'sales'),
                ]],
            ],
        ];
    }

    /** Payroll, invoices and pairs of companies have their own screens. */
    public static function canStartFrom(JournalEntry $entry): bool
    {
        return $entry->group_uuid === null
            && ! in_array($entry->meta['source'] ?? null, ['payroll', 'invoice', 'rule'], true)
            && ! in_array($entry->type, [JournalType::Reversal, JournalType::OpeningBalance, JournalType::Value], true)
            && $entry->lines->every(fn (JournalLine $l) => $l->account->counterpart_entity_id === null && $l->person_id === null);
    }

    /**
     * An entry as a rule: every different amount becomes a field, or a sum of
     * two others when it is one (995 = 1000 − 5). Its figures come back as
     * the values to try it with.
     *
     * @return array{name: string, description: string, definition: array<string, mixed>, values: array<string, string>, date: string}
     */
    public static function fromEntry(JournalEntry $entry): array
    {
        $books = $entry->entity->functional_currency;
        $fields = [];
        $values = [];
        /** @var list<array{key: string, currency: string, amount: BigDecimal}> $amounts */
        $amounts = [];
        $lines = [];
        /** @var array<int, string> $parties */
        $parties = [];
        $money = MoneyAccount::query()->whereIn('gl_account_id', $entry->lines->pluck('gl_account_id'))->whereNull('archived_at')->pluck('id', 'gl_account_id');

        foreach ($entry->lines as $l) {
            if ($l->account->system_key === 'fx_gain_loss' && ! collect($lines)->contains('side', 'balance')) {
                $lines[] = self::line('balance', (string) $l->gl_account_id, '');

                continue;
            }
            $amount = BigDecimal::of($l->amount);
            $formula = self::known($amounts, $amount, $l->currency_code);
            if ($formula === null) {
                $n = count($amounts) + 1;
                $formula = "amount_$n";
                $amounts[] = ['key' => $formula, 'currency' => $l->currency_code, 'amount' => $amount];
                $fields[] = self::field($formula, __('Amount :n', ['n' => $n]), 'amount', $l->currency_code === $books ? '' : $l->currency_code);
                $values[$formula] = Money::str($amount);
            }
            $rate = '';
            if ($l->currency_code !== $books) {
                // One field per rate: the same currency may be booked at two (paid at one, owed at another).
                $value = Money::str(BigDecimal::of($l->rate));
                $base = 'rate_'.mb_strtolower($l->currency_code);
                $rate = $base;
                for ($n = 1; isset($values[$rate]) && $values[$rate] !== $value;) {
                    $n++;
                    $rate = "{$base}_$n";
                }
                if (! isset($values[$rate])) {
                    $fields[] = [...self::field($rate, __('Rate :from → :to', ['from' => $l->currency_code, 'to' => $books]).($n > 1 ? " ($n)" : ''), 'number', '', false), 'help' => __('Leave empty to use the stored rate.')];
                    $values[$rate] = $value;
                }
            }
            $party = '';
            if ($l->counterparty_id !== null) {
                $party = $parties[$l->counterparty_id] ??= 'counterparty'.($parties === [] ? '' : '_'.(count($parties) + 1));
                if (! isset($values[$party])) {
                    $fields[] = self::field($party, __('Counterparty'), 'counterparty', '', false);
                    $values[$party] = (string) $l->counterparty_id;
                }
            }
            $account = (string) $l->gl_account_id;
            if (isset($money[$l->gl_account_id])) {
                // Money may come from another account next time.
                $account = '@'.($key = 'account_'.(1 + count(array_filter($fields, fn (array $f) => $f['kind'] === 'account'))));
                $same = array_search((string) $money[$l->gl_account_id], array_filter($values, fn (string $v, string $k) => str_starts_with($k, 'account_'), ARRAY_FILTER_USE_BOTH), true);
                if ($same !== false) {
                    $account = '@'.$same;
                } else {
                    $fields[] = self::field($key, __('Account').' '.substr($key, 8), 'account');
                    $values[$key] = (string) $money[$l->gl_account_id];
                }
            }
            $lines[] = [
                ...self::line(BigDecimal::of($l->debit)->isPositive() ? 'debit' : 'credit', $account, $formula),
                'rate' => $rate,
                'counterparty' => $party !== '' ? '@'.$party : '',
                'description' => $l->description !== null && $l->description !== $entry->description ? mb_substr($l->description, 0, 255) : '',
            ];
        }

        return [
            'name' => mb_substr($entry->description, 0, 255), 'description' => '',
            'definition' => ['description' => '', 'fields' => $fields, 'lines' => $lines],
            'values' => $values, 'date' => $entry->date->toDateString(),
        ];
    }

    /** @param list<array{key: string, currency: string, amount: BigDecimal}> $amounts */
    private static function known(array $amounts, BigDecimal $amount, string $currency): ?string
    {
        $same = array_values(array_filter($amounts, fn (array $a) => $a['currency'] === $currency));
        foreach ($same as $a) {
            if ($a['amount']->isEqualTo($amount)) {
                return $a['key'];
            }
        }
        foreach ($same as $i => $a) {
            foreach ($same as $j => $b) {
                if ($i !== $j && $a['amount']->minus($b['amount'])->isEqualTo($amount)) {
                    return "{$a['key']} - {$b['key']}";
                }
                if ($i < $j && $a['amount']->plus($b['amount'])->isEqualTo($amount)) {
                    return "{$a['key']} + {$b['key']}";
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function field(string $key, string $label, string $kind, string $currency = '', bool $required = true): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => $kind, 'required' => $required, 'currency' => $currency, 'help' => ''];
    }

    /** @return array<string, string> */
    private static function line(string $side, string $account, string $amount): array
    {
        return ['side' => $side, 'account' => $account, 'amount' => $amount, 'currency' => '', 'rate' => '', 'counterparty' => '', 'description' => ''];
    }
}
