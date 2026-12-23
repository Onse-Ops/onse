<?php

namespace App\Ledger\Rules;

use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Ledger\Operations\RecordManualJournal;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PostingRule;
use App\Models\PostingRuleVersion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Books an operation by a posting rule: the values of its form become
 * balanced lines. `build` works them out without saving anything (preview);
 * `handle` records the entry. Errors about a value are keyed "values.KEY".
 */
final class RecordByRule
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support, private readonly RecordManualJournal $journal) {}

    /**
     * @param  array<string, mixed>  $values  by field key
     */
    public function handle(PostingRule $rule, PostingRuleVersion $version, CarbonImmutable $date, ?string $description, array $values, User $user, bool $post, ?JournalEntry $draft = null): JournalEntry
    {
        $entity = $rule->entity;
        $built = $this->build($entity, $version->definition, $date, $values, $description, $rule->name);
        $meta = [
            'source' => 'rule',
            'rule_id' => $rule->id,
            'rule_version_id' => $version->id,
            // As typed, so a draft reopens in its form and the entry shows what it was made from.
            'values' => $built['values'],
            'own_description' => filled($description),
        ];

        return DB::transaction(function () use ($rule, $version, $entity, $date, $built, $user, $meta, $post, $draft) {
            // Saving, turning off and deleting a rule take the same lock.
            $now = PostingRule::query()->whereKey($rule->id)->lockForUpdate()->first();
            if ($now === null || $now->version !== $version->version || ($draft === null && ! $now->is_active)) {
                throw new LedgerException(__('This rule was changed meanwhile. Reload the page and check the entry again.'), 'entry');
            }
            $entry = $draft
                ? $this->ledger->updateDraft($draft, $date, $built['description'], $built['lines'], $user, $meta)
                : $this->ledger->createDraft($entity, $date, $built['description'], JournalType::Rule, $built['lines'], $user, $meta);

            return $post ? app(Approvals::class)->postOrHold($this->ledger, $entry, $user) : $entry;
        });
    }

    /**
     * @param  array{description: string, fields: list<array<string, mixed>>, lines: list<array<string, mixed>>}  $definition
     * @param  array<string, mixed>  $input
     * @return array{description: string, values: array<string, string>, lines: list<LineInput>}
     */
    public function build(Entity $entity, array $definition, CarbonImmutable $date, array $input, ?string $description, string $ruleName): array
    {
        $values = $this->values($entity, $definition['fields'], $input);
        // The rule's name also when its description comes out empty (optional fields left blank).
        $description = filled($description) ? trim((string) $description) : ($this->describe($definition['description'], $values) ?: $ruleName);

        $rows = [];
        $balanceAt = null;
        $total = BigDecimal::zero();
        foreach ($definition['lines'] as $i => $line) {
            if ($line['side'] === 'balance') {
                $balanceAt = $i;
                // Keeps its place among the lines; filled in below.
                $rows[$i] = [];

                continue;
            }
            $row = $this->row($entity, $line, $i, $values);
            if ($row === null) {
                continue;
            }
            $rows[$i] = $row;
            $functional = Money::convert(
                Money::of($row['amount']),
                $this->support->rate($row['currency'], $entity, $date, $row['rate'], "lines.$i.rate"),
                $entity->functional_currency,
            );
            $total = $row['side'] === 'debit' ? $total->plus($functional) : $total->minus($functional);
        }

        if ($balanceAt !== null) {
            if ($total->isZero()) {
                unset($rows[$balanceAt]);
            } else {
                $line = $definition['lines'][$balanceAt];
                $account = $this->account($entity, $line['account'], $entity->functional_currency, $balanceAt, $values);
                $rows[$balanceAt] = [
                    'account_id' => $account->id,
                    'side' => $total->isPositive() ? 'credit' : 'debit',
                    'amount' => (string) $total->abs(),
                    'currency' => $entity->functional_currency,
                    'rate' => null,
                    'counterparty_id' => $this->counterparty($line, $values),
                    'description' => $line['description'] !== '' ? $this->describe($line['description'], $values) : null,
                ];
            }
        }

        return [
            'description' => $description,
            'values' => array_map(fn (array $v) => $v['raw'], $values),
            'lines' => $this->journal->lines($entity, $date, $description, $rows),
        ];
    }

    /**
     * The typed values, checked against their fields.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, array{kind: string, raw: string, number: ?BigDecimal, currency: ?string, id: ?int, gl: ?GlAccount, text: string}>
     */
    private function values(Entity $entity, array $fields, array $input): array
    {
        $values = [];
        foreach ($fields as $f) {
            $key = $f['key'];
            $raw = $input[$key] ?? null;
            $raw = is_scalar($raw) ? trim((string) $raw) : '';
            if ($raw === '' && $f['required']) {
                throw new LedgerException(__('Fill in “:label”.', ['label' => $f['label']]), "values.$key");
            }
            $value = ['kind' => $f['kind'], 'raw' => $raw, 'number' => null, 'currency' => null, 'id' => null, 'gl' => null, 'text' => $raw];
            if ($raw !== '') {
                $value = [...$value, ...match ($f['kind']) {
                    'account' => $this->accountValue($entity, $raw, "values.$key"),
                    'currency' => $this->currencyValue($raw, "values.$key"),
                    'counterparty' => $this->counterpartyValue($raw, "values.$key"),
                    'number' => ['number' => $this->support->decimal($raw, "values.$key")],
                    'text' => ['text' => mb_substr($raw, 0, 255), 'raw' => mb_substr($raw, 0, 255)],
                    default => [],
                }];
            }
            $values[$key] = $value;
        }

        // Amounts last: their currency may come from another field.
        foreach ($fields as $f) {
            if ($f['kind'] !== 'amount') {
                continue;
            }
            $key = $f['key'];
            $currency = $this->currency($f['currency'], $values) ?? ($f['currency'] === '' ? $entity->functional_currency : null);
            $raw = $values[$key]['raw'];
            if ($raw === '') {
                // Left out: nothing to book for it.
                $values[$key] = [...$values[$key], 'number' => BigDecimal::zero(), 'currency' => $currency, 'text' => '0'];

                continue;
            }
            if ($currency === null) {
                throw new LedgerException(__('Choose the currency or account “:label” is in first.', ['label' => $f['label']]), "values.$key");
            }
            $number = $this->support->amount($raw, "values.$key", $currency);
            if ($number->isNegative()) {
                throw new LedgerException(__('Enter the amount without a minus sign.'), "values.$key");
            }
            $values[$key] = [...$values[$key], 'number' => $number, 'currency' => $currency, 'text' => Money::str($number).' '.$currency];
        }

        return $values;
    }

    /** @return array{gl: GlAccount, currency: string, text: string} */
    private function accountValue(Entity $entity, string $raw, string $at): array
    {
        /** @var MoneyAccount $account */
        $account = $this->support->moneyAccount($raw, $entity, $at);

        return ['gl' => $account->glAccount, 'currency' => $account->currency_code, 'text' => $account->name];
    }

    /** @return array{currency: string} */
    private function currencyValue(string $raw, string $at): array
    {
        if (! Currency::query()->where('code', $raw)->where('is_active', true)->exists()) {
            throw new LedgerException(__('Choose a currency from the list.'), $at);
        }

        return ['currency' => $raw];
    }

    /** @return array{id: int, text: string} */
    private function counterpartyValue(string $raw, string $at): array
    {
        $counterparty = ctype_digit($raw) ? Counterparty::query()->active()->find((int) $raw) : null;
        if ($counterparty === null) {
            throw new LedgerException(__('Choose a counterparty from the list.'), $at);
        }

        return ['id' => $counterparty->id, 'text' => $counterparty->name];
    }

    /**
     * One line of the rule with its figures; null when its amount is zero.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, array<string, mixed>>  $values
     * @return array<string, mixed>|null
     */
    private function row(Entity $entity, array $line, int $i, array $values): ?array
    {
        $at = "lines.$i";
        $formula = Formula::parse($line['amount'], "$at.amount");
        $amount = $formula->evaluate($this->numbers($values, $formula, "$at.amount"));

        $currency = $this->currency($line['currency'], $values);
        if ($currency === null && $line['currency'] === '') {
            $used = array_values(array_unique(array_filter(array_map(
                // An amount left empty says nothing about the currency.
                fn (string $name) => $values[$name]['kind'] === 'amount' && $values[$name]['raw'] !== '' ? $values[$name]['currency'] : null,
                $formula->names(),
            ))));
            if (count($used) > 1) {
                throw new LedgerException(__('Line :n mixes amounts in :currencies: choose its currency in the rule.', ['n' => $i + 1, 'currencies' => implode(', ', $used)]), "$at.currency");
            }
            $currency = $used[0] ?? $entity->functional_currency;
        }
        if ($currency === null) {
            if ($amount->isZero()) {
                return null;
            }
            throw new LedgerException(__('Line :n has no currency: fill in the field that gives it.', ['n' => $i + 1]), "$at.currency");
        }

        $amount = Money::round($amount, $currency);
        if ($amount->isZero()) {
            return null;
        }
        if ($amount->isNegative()) {
            throw new LedgerException(__('Line :n comes out negative (:amount :currency). Check the amounts.', ['n' => $i + 1, 'amount' => Money::str($amount), 'currency' => $currency]), "$at.amount");
        }

        return [
            'account_id' => $this->account($entity, $line['account'], $currency, $i, $values)->id,
            'side' => $line['side'],
            'amount' => Money::str($amount),
            'currency' => $currency,
            'rate' => $currency === $entity->functional_currency ? null : $this->rate($line['rate'], $values, "$at.rate"),
            'counterparty_id' => $this->counterparty($line, $values),
            'description' => $line['description'] !== '' ? $this->describe($line['description'], $values) : null,
        ];
    }

    /**
     * Books' currency per unit; null = the stored rate of the day, also when
     * the field it names was left empty.
     *
     * @param  array<string, array<string, mixed>>  $values
     */
    private function rate(string $text, array $values, string $at): ?string
    {
        if ($text === '') {
            return null;
        }
        $formula = Formula::parse($text, $at);
        foreach ($formula->names() as $name) {
            if ($values[$name]['kind'] === 'number' && $values[$name]['raw'] === '') {
                return null;
            }
        }
        $rate = $formula->evaluate($this->numbers($values, $formula, $at))->toScale(Money::SCALE, RoundingMode::HalfUp);
        if (! $rate->isPositive()) {
            throw new LedgerException(__('The exchange rate must be greater than zero.'), $at);
        }

        return (string) $rate;
    }

    /**
     * @param  array<string, array<string, mixed>>  $values
     * @return array<string, BigDecimal>
     */
    private function numbers(array $values, Formula $formula, string $at): array
    {
        $numbers = [];
        foreach ($formula->names() as $name) {
            $value = $values[$name] ?? null;
            if ($value === null || ! in_array($value['kind'], ['amount', 'number'], true)) {
                throw new LedgerException(__('The formula uses “:name”, which is not a field with a number.', ['name' => $name]), $at);
            }
            if ($value['number'] === null) {
                // A blank factor or percentage is not zero: ask for it.
                throw new LedgerException(__('This number is needed to work out the entry.'), "values.$name");
            }
            $numbers[$name] = $value['number'];
        }

        return $numbers;
    }

    /** @param array<string, array<string, mixed>> $values */
    private function currency(string $ref, array $values): ?string
    {
        return str_starts_with($ref, '@') ? ($values[substr($ref, 1)]['currency'] ?? null) : ($ref !== '' ? $ref : null);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, array<string, mixed>>  $values
     */
    private function counterparty(array $line, array $values): ?int
    {
        return $line['counterparty'] !== '' ? ($values[substr($line['counterparty'], 1)]['id'] ?? null) : null;
    }

    /** @param array<string, array<string, mixed>> $values */
    private function account(Entity $entity, string $ref, string $currency, int $i, array $values): GlAccount
    {
        $at = "lines.$i.account_id";
        if (str_starts_with($ref, '@')) {
            $key = substr($ref, 1);
            $account = $values[$key]['gl'] ?? throw new LedgerException(__('Choose an account of :entity.', ['entity' => $entity->code]), "values.$key");
        } elseif (str_starts_with($ref, 'group:')) {
            $found = RuleDefinition::byCurrency((int) substr($ref, 6))->where('entity_id', $entity->id)->where('currency_code', $currency)->limit(2)->get();
            if ($found->count() !== 1) {
                $group = GlAccount::query()->find((int) substr($ref, 6));
                throw new LedgerException($found->isEmpty()
                    ? __('“:group” has no account in :currency. Add it to the chart of accounts.', ['group' => $group?->label() ?? '?', 'currency' => $currency])
                    : __('“:group” has more than one account in :currency, so the rule can’t tell which to use.', ['group' => $group?->label() ?? '?', 'currency' => $currency]), $at);
            }
            $account = $found->first();
        } else {
            $account = GlAccount::query()->where('entity_id', $entity->id)->find((int) $ref);
            if ($account === null) {
                throw new LedgerException(__('Choose an account of :entity.', ['entity' => $entity->code]), $at);
            }
        }
        if (! $account->is_postable || ! $account->is_active) {
            throw new LedgerException(__('Account :code cannot be posted to.', ['code' => $account->code]), $at);
        }
        // A manual journal would take the account's currency; here that would change the amount's meaning.
        if ($account->currency_code !== null && $account->currency_code !== $currency) {
            throw new LedgerException(__('Account :code only accepts :currency.', ['code' => $account->code, 'currency' => $account->currency_code]), $at);
        }

        return $account;
    }

    /** @param array<string, array<string, mixed>> $values */
    private function describe(string $template, array $values): string
    {
        $replace = [];
        foreach ($values as $key => $v) {
            $replace['{'.$key.'}'] = (string) $v['text'];
        }

        return mb_substr(trim(strtr($template, $replace)), 0, 500);
    }
}
