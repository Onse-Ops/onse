<?php

namespace App\Ledger;

use App\Enums\AccountType;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What is owned or owed besides money: a house, a car, a mortgage. Each is a
 * balance-sheet account of its own, whose value a person states
 * (Operations\RecordValue). Accounts the engine books to (money, receivables,
 * tax, intercompany) are not things: their balance follows from entries.
 */
final class Things
{
    /**
     * @param  list<int>  $entityIds
     * @return Builder<GlAccount>
     */
    public static function of(array $entityIds): Builder
    {
        return self::base($entityIds)->where('is_postable', true)
            // A kind is listed only once something was booked to it directly.
            ->where(fn (Builder $q) => $q->whereHas('lines')->orWhereHas('parent', fn (Builder $p) => $p->whereNotNull('parent_id')));
    }

    /**
     * What a new thing can be ("Fixed assets", "Loans payable"): the accounts
     * right below Assets and Liabilities.
     *
     * @param  list<int>  $entityIds
     * @return Builder<GlAccount>
     */
    public static function kinds(array $entityIds): Builder
    {
        return self::base($entityIds)->whereHas('parent', fn (Builder $p) => $p->whereNull('parent_id'));
    }

    /**
     * What the books say each is worth, or how much is owed, on a day (in the
     * books' currency; more owned, or more owed, is positive).
     *
     * @param  list<int>  $accountIds
     * @return array<int, BigDecimal> by account id; accounts without entries are left out
     */
    public static function values(array $accountIds, CarbonImmutable $on): array
    {
        return DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereIn('l.gl_account_id', $accountIds)
            ->whereDate('e.date', '<=', $on->toDateString())
            ->groupBy('l.gl_account_id', 'a.type')
            ->selectRaw('l.gl_account_id, a.type, sum(l.debit) as debit, sum(l.credit) as credit')
            ->get()
            ->mapWithKeys(function (object $r) {
                $net = BigDecimal::of((string) $r->debit)->minus((string) $r->credit);

                return [(int) $r->gl_account_id => $r->type === AccountType::Liability->value ? $net->negated() : $net];
            })
            ->all();
    }

    /**
     * Value updates of these companies that still count: not reversed, drafts
     * waiting for approval included.
     *
     * @param  list<int>  $entityIds
     * @return Builder<JournalEntry>
     */
    public static function updates(array $entityIds): Builder
    {
        return JournalEntry::query()->whereIn('entity_id', $entityIds)->where('type', JournalType::Value)->whereDoesntHave('reversedBy');
    }

    /**
     * Lines that still count: not of a reversed entry, nor of its reversal. A
     * thing without any is as good as new.
     *
     * @param  Builder<JournalLine>  $lines
     */
    public static function standing(Builder $lines): void
    {
        $lines->whereHas('entry', fn (Builder $e) => $e->whereNull('reversal_of_id')->whereDoesntHave('reversedBy'));
    }

    /**
     * The difference was worked out when the update was made: refuses posting
     * one that waited while something else was booked, or the books would not
     * say what the person did.
     */
    public static function assertStillTrue(JournalEntry $entry): void
    {
        $id = (int) ($entry->meta['account_id'] ?? 0);
        $line = $entry->lines()->with('account')->where('gl_account_id', $id)->firstOrFail();
        $change = BigDecimal::of($line->debit)->minus($line->credit);
        if ($line->account->type === AccountType::Liability) {
            $change = $change->negated();
        }
        $now = self::values([$id], CarbonImmutable::parse($entry->date))[$id] ?? BigDecimal::zero();
        if (! $now->plus($change)->isEqualTo((string) ($entry->meta['books'] ?? ''))) {
            throw new LedgerException(__('Something else was booked for it since this was saved, so the difference no longer fits. Delete this draft and update the value again.'), 'post');
        }
    }

    /**
     * A value update is undone on its own day, or both amounts would stand in
     * between and a value stated for those days would come out wrong. Later
     * updates are differences to it, so they go first.
     */
    public static function reversalDate(JournalEntry $entry, ?CarbonImmutable $date): CarbonImmutable
    {
        // The lock an update takes, so none is added on top meanwhile.
        Entity::query()->whereKey($entry->entity_id)->lock(Entity::BOOKS_LOCK)->first();
        $day = CarbonImmutable::parse($entry->date)->startOfDay();
        if ($date !== null && ! $date->isSameDay($day)) {
            throw new LedgerException(__('A value update is reversed on its own day: :date.', ['date' => $day->toDateString()]), 'date');
        }
        $later = self::updates([$entry->entity_id])->where('status', JournalStatus::Posted)
            ->where('meta->account_id', (int) ($entry->meta['account_id'] ?? 0))
            ->where(fn (Builder $q) => $q->whereDate('date', '>', $day->toDateString())
                ->orWhere(fn (Builder $s) => $s->whereDate('date', $day->toDateString())->where('id', '>', $entry->id)))
            ->exists();
        if ($later) {
            throw new LedgerException(__('Its value was updated again after this. Reverse the later update first.'), 'date');
        }

        return $day;
    }

    /** Add one under $kind, with the next free code. */
    public static function add(Entity $entity, mixed $kindId, string $name): GlAccount
    {
        $kind = self::kinds([$entity->id])->whereKey((int) $kindId)->first();
        if ($kind === null) {
            throw new LedgerException(__('Choose what it is from the list.'), 'kind_id');
        }
        if (GlAccount::query()->where('parent_id', $kind->id)->where('is_active', true)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new LedgerException(__('“:name” is in the list already: update its value instead.', ['name' => $name]), 'name');
        }

        return ChartOfAccounts::createChild($kind, $name);
    }

    /**
     * @param  list<int>  $entityIds
     * @return Builder<GlAccount>
     */
    private static function base(array $entityIds): Builder
    {
        return GlAccount::query()->whereIn('entity_id', $entityIds)
            ->whereIn('type', [AccountType::Asset, AccountType::Liability])
            ->where('is_active', true)
            ->whereNull('system_key')
            ->whereNull('counterpart_entity_id')
            ->where('is_intercompany', false)
            // Kept in one currency (client funds): a balance someone holds, not an opinion.
            ->whereNull('currency_code')
            ->whereDoesntHave('moneyAccount');
    }
}
