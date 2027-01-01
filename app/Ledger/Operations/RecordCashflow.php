<?php

namespace App\Ledger\Operations;

use App\Enums\AccountType;
use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\User;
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
 */
final class RecordCashflow
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $input  entity_id, date, money_account_id, category_id, amount, rate?, counterparty_id?, description
     */
    public function handle(JournalType $type, array $input, User $user, bool $post, ?JournalEntry $draft = null): JournalEntry
    {
        $entity = Entity::query()->findOrFail((int) $input['entity_id']);
        $date = CarbonImmutable::parse($input['date'])->startOfDay();
        $isExpense = $type === JournalType::Expense;

        $money = $this->support->moneyAccount($input['money_account_id'], $entity, 'money_account_id');
        $category = $this->support->category($input['category_id'], $entity, $isExpense ? AccountType::Expense : AccountType::Revenue, refunds: ! $isExpense);
        $currency = $money->currency_code;
        $amount = $this->support->positiveAmount($input['amount'], 'amount', $currency);
        $rate = $this->support->rate($currency, $entity, $date, $input['rate'] ?? null);
        $counterparty = isset($input['counterparty_id']) ? (int) $input['counterparty_id'] : null;
        $description = (string) $input['description'];

        $lines = [
            new LineInput($category, $isExpense, $currency, $amount, $rate, $counterparty, $description),
            new LineInput($money->glAccount, ! $isExpense, $currency, $amount, $rate, $counterparty, $description),
        ];

        $meta = [
            'money_account_id' => $money->id,
            'category_id' => $category->id,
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
}
