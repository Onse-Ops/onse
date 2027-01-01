<?php

namespace App\Ledger\Operations;

use App\Enums\AccountType;
use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Expense: money leaves an account into an expense category.
 * Income:  money arrives in an account from a revenue category.
 *
 *   Expense  Dr category      Cr money account
 *   Income   Dr money account Cr category
 *
 * Income may name a spending category too: a refund, which lowers that cost.
 *
 * Both lines carry the same amount and rate, so the entry always balances.
 * Split into parts, each part has its own category line; the parts add up to
 * the amount exactly.
 */
final class RecordCashflow
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $input  entity_id, date, money_account_id, category_id, amount, splits? (list of category_id + amount, instead of category_id), rate?, counterparty_id?, description
     */
    public function handle(JournalType $type, array $input, User $user, bool $post, ?JournalEntry $draft = null): JournalEntry
    {
        $entity = Entity::query()->findOrFail((int) $input['entity_id']);
        $date = CarbonImmutable::parse($input['date'])->startOfDay();
        $isExpense = $type === JournalType::Expense;

        $money = $this->support->moneyAccount($input['money_account_id'], $entity, 'money_account_id');
        $currency = $money->currency_code;
        $amount = $this->support->positiveAmount($input['amount'], 'amount', $currency);
        $rate = $this->support->rate($currency, $entity, $date, $input['rate'] ?? null);
        $counterparty = isset($input['counterparty_id']) ? (int) $input['counterparty_id'] : null;
        $description = (string) $input['description'];

        $splits = is_array($input['splits'] ?? null) ? array_values($input['splits']) : [];
        $category = null;
        if ($splits === []) {
            $category = $this->category($input['category_id'] ?? 0, $entity, $isExpense);
            $parts = [new LineInput($category, $isExpense, $currency, $amount, $rate, $counterparty, $description)];
        } else {
            $parts = $this->parts($splits, $entity, $isExpense, $currency, $amount, $rate, $counterparty, $description);
        }

        $lines = [
            ...$parts,
            new LineInput($money->glAccount, ! $isExpense, $currency, $amount, $rate, $counterparty, $description),
        ];

        $meta = [
            'money_account_id' => $money->id,
            'category_id' => $category?->id,
            ...($splits === [] ? [] : ['splits' => array_map(fn (LineInput $l) => ['category_id' => $l->account->id, 'amount' => (string) $l->amount], $parts)]),
            'amount' => (string) $amount,
            'rate' => filled($input['rate'] ?? null) ? (string) $input['rate'] : null,
            'counterparty_id' => $counterparty,
            // e.g. 'bank_import': the entry is then changed from its inbox.
            ...(isset($input['source']) ? ['source' => (string) $input['source']] : []),
        ];

        return DB::transaction(function () use ($entity, $date, $description, $type, $lines, $user, $meta, $post, $draft) {
            $entry = $draft
                ? $this->ledger->updateDraft($draft, $date, $description, $lines, $user, $meta)
                : $this->ledger->createDraft($entity, $date, $description, $type, $lines, $user, $meta);

            // Above the approval limit it stays a draft for a second approver.
            return $post ? app(Approvals::class)->postOrHold($this->ledger, $entry, $user) : $entry;
        });
    }

    private function category(mixed $id, Entity $entity, bool $isExpense, string $field = 'category_id'): GlAccount
    {
        return $this->support->category($id, $entity, $isExpense ? AccountType::Expense : AccountType::Revenue, $field, refunds: ! $isExpense);
    }

    /**
     * @param  list<mixed>  $splits
     * @return list<LineInput>
     */
    private function parts(array $splits, Entity $entity, bool $isExpense, string $currency, BigDecimal $amount, BigDecimal $rate, ?int $counterparty, string $description): array
    {
        if (count($splits) < 2) {
            throw new LedgerException(__('Split into at least two parts.'), 'splits');
        }
        $parts = [];
        $left = $amount;
        foreach ($splits as $i => $split) {
            $split = is_array($split) ? $split : [];
            $part = $this->support->positiveAmount($split['amount'] ?? '', "splits.$i.amount", $currency);
            $parts[] = [$this->category($split['category_id'] ?? 0, $entity, $isExpense, "splits.$i.category_id"), $part];
            $left = $left->minus($part);
        }
        if (! $left->isZero()) {
            throw new LedgerException(__('The parts must add up to :total :currency: the difference is :left.', [
                'total' => Money::str($amount), 'currency' => $currency, 'left' => Money::str($left),
            ]), 'splits');
        }

        $booked = $this->share(array_column($parts, 1), $this->support->functional($amount, $rate, $entity), $rate, $entity);

        return array_map(
            fn (array $p, BigDecimal $functional) => new LineInput($p[0], $isExpense, $currency, $p[1], $rate, $counterparty, $description, $functional),
            $parts, $booked,
        );
    }

    /**
     * The parts in the books' currency, adding up to $total. Each is rounded on
     * its own but never to nothing; the largest ones take the difference.
     *
     * @param  list<BigDecimal>  $parts
     * @return list<BigDecimal>
     */
    private function share(array $parts, BigDecimal $total, BigDecimal $rate, Entity $entity): array
    {
        $unit = Money::minorUnit($entity->functional_currency);
        if ($total->isLessThan($unit->multipliedBy(count($parts)))) {
            throw new LedgerException(__('This amount is too small in :currency to split into :n parts.', ['currency' => $entity->functional_currency, 'n' => count($parts)]), 'splits');
        }

        $booked = [];
        $difference = $total;
        foreach ($parts as $part) {
            $functional = $this->support->functional($part, $rate, $entity);
            $booked[] = $functional = $functional->isLessThan($unit) ? $unit : $functional;
            $difference = $difference->minus($functional);
        }
        // At most one unit per part, so this ends quickly and never empties a part.
        $step = $difference->isNegative() ? $unit->negated() : $unit;
        while (! $difference->isZero()) {
            $largest = 0;
            foreach ($booked as $i => $functional) {
                $largest = $functional->isGreaterThan($booked[$largest]) ? $i : $largest;
            }
            $booked[$largest] = $booked[$largest]->plus($step);
            $difference = $difference->minus($step);
        }

        return array_values($booked);
    }
}
