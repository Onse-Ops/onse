<?php

namespace App\Ledger\Operations;

use App\Enums\AccountType;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Ledger\Things;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Update value": a person says what a thing is worth, or what is owed, on a
 * day, and the difference to the books is booked. Its first value goes
 * against the opening balance (they had it already), later ones against
 * "Change in value". No money moves.
 */
final class RecordValue
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $input  account_id, or kind_id + name for a new thing; date, amount, currency?, rate?,
     *                                       start? (the difference was there before the books; always so when nothing is booked yet)
     */
    public function handle(Entity $entity, array $input, User $user): JournalEntry
    {
        $date = CarbonImmutable::parse($input['date'])->startOfDay();
        if ($date->gt(CarbonImmutable::today())) {
            throw new LedgerException(__('Choose a date that is not in the future.'), 'date');
        }
        $currency = ($input['currency'] ?? null) ?: $entity->functional_currency;
        $stated = $this->support->amount($input['amount'] ?? null, 'amount', $currency);
        if ($stated->isNegative()) {
            throw new LedgerException(__('Enter zero or more.'), 'amount');
        }
        $rate = $this->support->rate($currency, $entity, $date, $input['rate'] ?? null);
        $value = Money::convert($stated, $rate, $entity->functional_currency);

        return DB::transaction(function () use ($entity, $input, $user, $date, $currency, $stated, $rate, $value) {
            // Posting takes the same lock, so the balance read here can't move before the difference is booked.
            Entity::query()->whereKey($entity->id)->lock(Entity::BOOKS_LOCK)->first();

            $thing = filled($input['account_id'] ?? null)
                ? Things::of([$entity->id])->whereKey((int) $input['account_id'])->first()
                : Things::add($entity, $input['kind_id'] ?? null, trim((string) ($input['name'] ?? '')));
            if ($thing === null) {
                throw new LedgerException(__('Choose what you want to update from the list.'), 'account_id');
            }

            $this->assertLatest($entity, $thing->id, $date);

            $now = Things::values([$thing->id], $date)[$thing->id] ?? BigDecimal::zero();
            $difference = $value->minus($now);
            if ($difference->isZero()) {
                throw new LedgerException(__('The books already say so: nothing to change.'), 'amount');
            }

            // Nothing there yet: it can only be what it starts with.
            $first = ! GlAccount::query()->whereKey($thing->id)->whereHas('lines', Things::standing(...))->exists();
            $start = $first || ($input['start'] ?? false);
            if ($start && Things::updates([$entity->id])->where('meta->account_id', $thing->id)->exists()) {
                throw new LedgerException(__('Its starting value was entered already: this is a change in value.'), 'start');
            }
            $description = __($start ? 'Starting value of :name: :amount :currency' : 'New value of :name: :amount :currency',
                ['name' => $thing->name, 'amount' => Money::str($stated), 'currency' => $currency], 'en');
            // More owned is a debit; more owed is a credit.
            $debit = $difference->isPositive() === ($thing->type === AccountType::Asset);
            $line = fn ($account, bool $side) => new LineInput($account, $side, $entity->functional_currency, $difference->abs(), BigDecimal::one(), null, $description);

            $entry = $this->ledger->createDraft($entity, $date, $description, JournalType::Value, [
                $line($thing, $debit),
                $line(ChartOfAccounts::system($entity, $start ? 'opening_balance' : 'value_change'), ! $debit),
            ], $user, [
                'account_id' => $thing->id,
                'value' => Money::str($stated),
                'currency' => $currency,
                'rate' => Money::str($rate),
                'start' => $start,
                // Nothing was booked to it before (Approvals).
                'first' => $first,
                // In the books' currency: what the balance must be once posted (Things::assertStillTrue).
                'books' => Money::str($value),
            ]);

            return app(Approvals::class)->postOrHold($this->ledger, $entry, $user);
        });
    }

    /**
     * A value before a later one would change that one too, and one waiting
     * for approval would be added on top of this.
     */
    private function assertLatest(Entity $entity, int $accountId, CarbonImmutable $date): void
    {
        $updates = Things::updates([$entity->id])->where('meta->account_id', $accountId);
        if ((clone $updates)->where('status', JournalStatus::Draft)->exists()) {
            throw new LedgerException(__('An update of it is waiting in the drafts. Post or delete that one first.'), 'account_id');
        }
        $later = (clone $updates)->where('status', JournalStatus::Posted)->whereDate('date', '>', $date->toDateString())->orderByDesc('date')->first();
        if ($later !== null) {
            throw new LedgerException(__('Its value was updated on :date already. Choose that day or a later one, or reverse that update first.', ['date' => $later->date->toDateString()]), 'date');
        }
    }
}
