<?php

namespace App\Ledger\Rules;

use App\Ledger\LedgerException;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The content of a rule, checked and normalised before it is saved or tried.
 *
 * - `fields`: {key, label, kind, required, currency, help}. `currency` of an
 *   amount: '' = the books' currency, a code, or '@key' of a currency or
 *   account field.
 * - `lines`: {side, account, amount, currency, rate, counterparty, description}.
 *   `account`: a chart account's id, 'group:ID' = the account under that
 *   header kept in the line's currency, or '@key' of an account field.
 *   `side` 'balance' = whatever is left, on the side that needs it.
 *   `currency` '' = that of the amounts used; `rate` '' = the stored rate.
 */
final class RuleDefinition
{
    public const KINDS = ['amount', 'number', 'currency', 'account', 'counterparty', 'text'];

    /**
     * @param  array<string, mixed>  $input
     * @return array{description: string, fields: list<array<string, mixed>>, lines: list<array<string, mixed>>}
     */
    public static function check(Entity $entity, array $input): array
    {
        $data = Validator::make(['definition' => $input], [
            'definition.description' => ['nullable', 'string', 'max:255'],
            'definition.fields' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'definition.fields.*' => ['array'],
            'definition.fields.*.key' => ['required', 'string', 'regex:/^'.Formula::NAME.'$/u', 'distinct:strict'],
            'definition.fields.*.label' => ['required', 'string', 'max:100'],
            'definition.fields.*.kind' => ['required', Rule::in(self::KINDS)],
            'definition.fields.*.required' => ['nullable', 'boolean'],
            'definition.fields.*.currency' => ['nullable', 'string', 'max:50'],
            'definition.fields.*.help' => ['nullable', 'string', 'max:255'],
            'definition.lines' => ['required', 'array', 'list', 'min:2', 'max:50'],
            'definition.lines.*' => ['array'],
            'definition.lines.*.side' => ['required', 'in:debit,credit,balance'],
            'definition.lines.*.account' => ['required', 'string', 'max:50'],
            'definition.lines.*.amount' => ['nullable', 'string', 'max:'.Formula::MAX_LENGTH],
            'definition.lines.*.currency' => ['nullable', 'string', 'max:50'],
            'definition.lines.*.rate' => ['nullable', 'string', 'max:'.Formula::MAX_LENGTH],
            'definition.lines.*.counterparty' => ['nullable', 'string', 'max:50'],
            'definition.lines.*.description' => ['nullable', 'string', 'max:255'],
        ], [
            'definition.fields.*.key.regex' => __('Start the name with a letter and use only letters, digits and _.'),
            'definition.fields.*.key.distinct' => __('Two fields have the same name.'),
        ], [
            'definition.fields' => __('fields'), 'definition.fields.*.key' => __('name in formulas'), 'definition.fields.*.label' => __('label'),
            'definition.lines' => __('lines'), 'definition.lines.*.account' => __('account'), 'definition.lines.*.side' => __('side'),
        ])->validate()['definition'];

        $fields = array_map(fn (array $f) => [
            'key' => (string) $f['key'],
            'label' => trim((string) $f['label']),
            'kind' => (string) $f['kind'],
            'required' => (bool) ($f['required'] ?? false),
            'currency' => $f['kind'] === 'amount' ? (string) ($f['currency'] ?? '') : '',
            'help' => (string) ($f['help'] ?? ''),
        ], array_values($data['fields']));
        $kinds = array_column($fields, 'kind', 'key');

        foreach ($fields as $i => $f) {
            self::checkCurrency($f['currency'], $kinds, "definition.fields.$i.currency");
        }

        $lines = [];
        $balances = 0;
        foreach (array_values($data['lines']) as $i => $l) {
            $at = "definition.lines.$i";
            $line = [
                'side' => (string) $l['side'],
                'account' => (string) $l['account'],
                'amount' => trim((string) ($l['amount'] ?? '')),
                'currency' => (string) ($l['currency'] ?? ''),
                'rate' => trim((string) ($l['rate'] ?? '')),
                'counterparty' => (string) ($l['counterparty'] ?? ''),
                'description' => trim((string) ($l['description'] ?? '')),
            ];
            self::checkAccount($entity, $line, $kinds, "$at.account");
            if ($line['side'] === 'balance') {
                // The remainder is a figure in the books' currency.
                $line = [...$line, 'amount' => '', 'currency' => '', 'rate' => ''];
                if (++$balances > 1) {
                    throw new LedgerException(__('Only one line can take whatever is left.'), "$at.side");
                }
            } else {
                if ($line['amount'] === '') {
                    throw new LedgerException(__('Enter the amount: a field or a formula.'), "$at.amount");
                }
                self::checkFormula($line['amount'], $kinds, "$at.amount");
                if ($line['rate'] !== '') {
                    self::checkFormula($line['rate'], $kinds, "$at.rate");
                }
                self::checkCurrency($line['currency'], $kinds, "$at.currency");
            }
            if ($line['counterparty'] !== '' && ($kinds[ltrim($line['counterparty'], '@')] ?? null) !== 'counterparty') {
                throw new LedgerException(__('Choose a counterparty field.'), "$at.counterparty");
            }
            $lines[] = $line;
        }

        return ['description' => trim((string) ($data['description'] ?? '')), 'fields' => $fields, 'lines' => $lines];
    }

    /** @param array<string, string> $kinds */
    private static function checkFormula(string $formula, array $kinds, string $at): void
    {
        foreach (Formula::parse($formula, $at)->names() as $name) {
            if (! in_array($kinds[$name] ?? null, ['amount', 'number'], true)) {
                throw new LedgerException(__('The formula uses “:name”, which is not a field with a number.', ['name' => $name]), $at);
            }
        }
    }

    /** @param array<string, string> $kinds */
    private static function checkCurrency(string $currency, array $kinds, string $at): void
    {
        $ok = $currency === '' || (str_starts_with($currency, '@')
            ? in_array($kinds[substr($currency, 1)] ?? null, ['currency', 'account'], true)
            : Currency::query()->where('code', $currency)->exists());
        if (! $ok) {
            throw new LedgerException(__('Choose a currency, or a field that gives one.'), $at);
        }
    }

    /**
     * @param  array<string, string>  $line
     * @param  array<string, string>  $kinds
     */
    private static function checkAccount(Entity $entity, array $line, array $kinds, string $at): void
    {
        $ref = $line['account'];
        if (str_starts_with($ref, '@')) {
            if (($kinds[substr($ref, 1)] ?? null) !== 'account') {
                throw new LedgerException(__('Choose an account of :entity.', ['entity' => $entity->code]), $at);
            }

            return;
        }
        if (str_starts_with($ref, 'group:')) {
            $header = GlAccount::query()->where('entity_id', $entity->id)->whereKey((int) substr($ref, 6))->where('is_postable', false)->first();
            if ($header === null || self::byCurrency($header->id)->doesntExist()) {
                throw new LedgerException(__('Choose a group whose accounts are each kept in one currency.'), $at);
            }

            return;
        }
        $account = ctype_digit($ref) ? GlAccount::query()->where('entity_id', $entity->id)->whereKey((int) $ref)->first() : null;
        if ($account === null) {
            throw new LedgerException(__('Choose an account of :entity.', ['entity' => $entity->code]), $at);
        }
        // Its other side is in another company's books: use an intercompany transfer.
        if ($account->counterpart_entity_id !== null) {
            throw new LedgerException(__('A rule books in one company only. Use an intercompany transfer for this account.'), $at);
        }
        if (! $account->is_postable || ! $account->is_active) {
            throw new LedgerException(__('Account :code cannot be posted to.', ['code' => $account->code]), $at);
        }
    }

    /**
     * The accounts under a header that are each kept in one currency.
     *
     * @return Builder<GlAccount>
     */
    public static function byCurrency(int $headerId): Builder
    {
        return GlAccount::query()->where('parent_id', $headerId)->whereNotNull('currency_code')
            ->where('is_postable', true)->where('is_active', true)->whereNull('counterpart_entity_id');
    }
}
