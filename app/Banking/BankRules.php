<?php

namespace App\Banking;

use App\Commitments\InboxPayment;
use App\Enums\AccountType;
use App\Enums\Permission;
use App\Jobs\ApplyBankRulesJob;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\LedgerException;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bank rules: the only writer, and what applies them. A rule always fills in
 * a waiting line (CategorySuggestions). One that someone told to book by
 * itself also books and posts the lines of a new import; those already
 * waiting stay for a person. Above the approval limit it leaves a draft.
 */
final class BankRules
{
    /** Lines looked at per job, so a long statement doesn't outlive the worker. */
    public const CHUNK = 200;

    public function __construct(private readonly BankInbox $inbox, private readonly ExchangeRates $rates) {}

    /**
     * @param  array{direction: string, text: string, category_id: int, counterparty_id: int|null, auto_post: bool}  $data
     * @param  bool  $replace  a rule with the same words is changed instead of refused
     */
    public function save(int $entityId, array $data, User $user, ?BankRule $rule = null, bool $replace = false): BankRule
    {
        $words = BankText::key($data['text']);
        if (! array_any(BankText::words($words), fn (string $w) => mb_strlen($w) >= 3)) {
            throw new LedgerException(__('Use at least one word of three letters or more.'), 'text');
        }
        if ($rule !== null && $rule->entity_id !== $entityId) {
            throw new LedgerException(__('A rule stays in its company. Add one in the other company instead.'), 'entity_id');
        }
        $type = $data['direction'] === 'out' ? AccountType::Expense : AccountType::Revenue;
        $category = GlAccount::query()->categories($type, refunds: $data['direction'] === 'in')->where('entity_id', $entityId)->whereKey($data['category_id'])->first();
        if ($category === null) {
            throw new LedgerException(__('Choose a category of this entity.'), 'category_id');
        }
        if ($data['auto_post'] && ! in_array($category->type, [AccountType::Expense, AccountType::Revenue], true)) {
            // Loans, dividends, owners' money: the approval limit doesn't look at those.
            throw new LedgerException(__('Only income and expenses can be booked without anyone looking.'), 'auto_post');
        }
        if ($data['auto_post'] && ! array_any(BankText::words($words), fn (string $w) => mb_strlen($w) >= 3 && ! BankText::startsGeneric($w))) {
            throw new LedgerException(__('These words are on many lines. To book without anyone looking, name the payee.'), 'text');
        }

        return DB::transaction(function () use ($entityId, $data, $words, $user, $rule, $replace) {
            // One at a time per company, so two people can't add the same rule.
            Entity::query()->whereKey($entityId)->lock(Entity::BOOKS_LOCK)->first();
            $same = BankRule::query()->where('entity_id', $entityId)->where('direction', $data['direction'])->where('words', $words)
                ->when($rule !== null, fn ($q) => $q->whereKeyNot($rule?->id))->first();
            if ($same !== null && ! $replace) {
                throw new LedgerException(__('There is a rule with these words already: “:text”.', ['text' => $same->text]), 'text');
            }
            $rule ??= $same ?? new BankRule(['created_by' => $user->id]);
            $rule->fill([
                'entity_id' => $entityId, 'direction' => $data['direction'], 'text' => trim($data['text']), 'words' => $words,
                'category_id' => $data['category_id'], 'counterparty_id' => $data['counterparty_id'], 'auto_post' => $data['auto_post'],
            ])->save();

            return $rule;
        });
    }

    /** "Always like this": a rule from a line being booked. */
    public function remember(BankImportRow $row, string $text, int $categoryId, ?int $counterpartyId, bool $autoPost, User $user): BankRule
    {
        if (! BankText::has($row, BankText::key($text))) {
            throw new LedgerException(__('This line does not have these words itself.'), 'rule.text');
        }
        try {
            return $this->save($row->moneyAccount->entity_id, [
                'direction' => BigDecimal::of($row->amount)->isNegative() ? 'out' : 'in',
                'text' => $text, 'category_id' => $categoryId, 'counterparty_id' => $counterpartyId, 'auto_post' => $autoPost,
            ], $user, replace: true);
        } catch (LedgerException $e) {
            throw new LedgerException($e->getMessage(), in_array($e->field, ['text', 'auto_post'], true) ? 'rule.'.$e->field : $e->field);
        }
    }

    /**
     * The rule for a line: of several that fit, the one that says most.
     *
     * @param  Collection<int, BankRule>  $rules  of the line's company
     */
    public static function pick(Collection $rules, BankImportRow $row): ?BankRule
    {
        return $rules->filter(fn (BankRule $r) => $r->matches($row))
            ->sortByDesc(fn (BankRule $r) => [mb_strlen($r->words), $r->id])->first();
    }

    /** After an import, once it is saved and its payments are recognised. Never lets a failure reach the import. */
    public static function runAfterCommit(BankImport $import, User $user): void
    {
        DB::afterCommit(function () use ($import, $user) {
            try {
                if (BankRule::query()->where('auto_post', true)->where('entity_id', $import->moneyAccount()->value('entity_id'))->exists()) {
                    ApplyBankRulesJob::dispatch($import->id, $user->id);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Book new lines of an import by the rules that may, CHUNK at a time.
     *
     * @return int|null the last line looked at, when there may be more
     */
    public function apply(BankImport $import, User $user, int $after = 0): ?int
    {
        $account = $import->moneyAccount;
        // Queued: they may have lost the right, or the account, since.
        if (! $user->can(Permission::FinancePost->value, $account->entity_id)) {
            return null;
        }
        $rows = $import->rows()->with('moneyAccount')->where('status', 'pending')->where('id', '>', $after)->orderBy('id')->limit(self::CHUNK)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $rules = BankRule::query()->with(['counterparty', 'category'])->where('entity_id', $account->entity_id)->get();
        $payments = InboxPayment::forLines('bank_import_row_id', $rows->pluck('id')->all());
        $known = new KnownMoney($account, $rows, $this->rates);
        foreach ($rows as $row) {
            // The best rule decides, also when it only suggests.
            $rule = self::pick($rules, $row);
            if ($rule === null || ! $rule->auto_post || $rule->counterparty?->archived_at !== null || $known->has($row, $rule)) {
                continue;
            }
            // It pays a commitment that says something else: a person chooses.
            $payment = $payments[$row->id] ?? null;
            if ($payment !== null && ($payment['categoryId'] !== $rule->category_id || $payment['counterpartyId'] !== $rule->counterparty_id)) {
                continue;
            }
            // A line that can't be booked (closed month, no rate) stays in the inbox.
            $this->inbox->bookMany([$row->id => [
                'category_id' => $rule->category_id, 'counterparty_id' => $rule->counterparty_id, 'bank_rule_id' => $rule->id,
            ]], $user, true);
        }

        return $rows->count() === self::CHUNK ? $rows->last()->id : null;
    }
}
