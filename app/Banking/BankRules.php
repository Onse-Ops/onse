<?php

namespace App\Banking;

use App\Enums\AccountType;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Jobs\ApplyBankRulesJob;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bank rules: the only writer, and what applies them. A rule always fills in
 * a waiting line (CategorySuggestions). One that someone told to book by
 * itself also books and posts the lines of a new import; those already
 * waiting stay for a person. Above the approval limit it leaves a draft.
 */
final class BankRules
{
    public function __construct(private readonly BankInbox $inbox) {}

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
        $type = $data['direction'] === 'out' ? AccountType::Expense : AccountType::Revenue;
        if (! GlAccount::query()->categories($type, refunds: $data['direction'] === 'in')->where('entity_id', $entityId)->whereKey($data['category_id'])->exists()) {
            throw new LedgerException(__('Choose a category of this entity.'), 'category_id');
        }

        return DB::transaction(function () use ($entityId, $data, $words, $user, $rule, $replace) {
            // One at a time per company, so two people can't add the same rule.
            Entity::query()->whereKey($entityId)->lockForUpdate()->first();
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
            throw new LedgerException($e->getMessage(), $e->field === 'text' ? 'rule.text' : $e->field);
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

    /** After an import, once it is saved and its payments are recognised. */
    public static function runAfterCommit(BankImport $import, User $user): void
    {
        DB::afterCommit(function () use ($import, $user) {
            if (BankRule::query()->where('auto_post', true)->where('entity_id', $import->moneyAccount()->value('entity_id'))->exists()) {
                ApplyBankRulesJob::dispatch($import->id, $user->id);
            }
        });
    }

    /** Book the new lines of an import by the rules that may. Returns how many. */
    public function apply(BankImport $import, User $user): int
    {
        $entityId = (int) $import->moneyAccount()->value('entity_id');
        $rules = BankRule::query()->where('entity_id', $entityId)->get();
        $booked = 0;
        foreach ($import->rows()->with('moneyAccount')->where('status', 'pending')->orderBy('id')->get() as $row) {
            // The best rule decides, also when it only suggests.
            $rule = self::pick($rules, $row);
            if ($rule === null || ! $rule->auto_post || $this->mayBeKnown($row, $rule)) {
                continue;
            }
            // A line that can't be booked (closed month, no rate) stays in the inbox.
            $booked += $this->inbox->bookMany([$row->id => [
                'category_id' => $rule->category_id, 'counterparty_id' => $rule->counterparty_id, 'bank_rule_id' => $rule->id,
            ]], $user, true)['booked'];
        }

        return $booked;
    }

    /**
     * Whether the money may be in the books already, or pay an open invoice:
     * nobody is there to notice it counted twice, so a person decides.
     */
    private function mayBeKnown(BankImportRow $row, BankRule $rule): bool
    {
        $account = $row->moneyAccount;
        $amount = BigDecimal::of($row->amount);
        $side = $amount->isNegative() ? 'credit' : 'debit';

        $recorded = JournalLine::query()->where('gl_account_id', $account->gl_account_id)->where($side, '>', 0)
            ->whereHas('entry', fn ($q) => $q
                ->whereDate('date', '>=', $row->date->subDays(BankInbox::MATCH_WINDOW_DAYS))->whereDate('date', '<=', $row->date->addDays(BankInbox::MATCH_WINDOW_DAYS))
                ->whereNull('reversal_of_id')->whereDoesntHave('reversedBy'))
            // Entries other lines of this account stand for are theirs.
            ->whereNotIn('journal_entry_id', BankImportRow::query()->where('money_account_id', $account->id)->whereNotNull('journal_entry_id')->select('journal_entry_id'))
            ->get(['id', 'amount'])
            ->contains(fn (JournalLine $l) => BigDecimal::of($l->amount)->isEqualTo($amount->abs()));

        return $recorded || Invoice::query()->where('entity_id', $account->entity_id)->where('status', InvoiceStatus::Issued)
            ->where('kind', $amount->isNegative() ? InvoiceKind::Purchase : InvoiceKind::Sales)->get()
            ->contains(fn (Invoice $i) => Money::of($i->due())->isPositive() && (
                ($rule->counterparty_id !== null && $i->counterparty_id === $rule->counterparty_id)
                || ($i->currency_code === $account->currency_code && Money::of($i->due())->isEqualTo($amount->abs()))));
    }
}
