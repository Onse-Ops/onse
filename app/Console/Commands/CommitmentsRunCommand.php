<?php

namespace App\Console\Commands;

use App\Commitments\ExpectedPayments;
use App\Commitments\PaymentMatcher;
use App\Commitments\Schedule;
use App\Enums\JournalType;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\RecordCashflow;
use App\Models\Commitment;
use App\Modules\Module;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Daily: lays out expected payments, then moves due commitments on to their next date, drafting a transaction
 * for those set to (PRD §5.4). Drafts are reviewed and posted by people; a
 * missed run catches up (max 12 drafts at once).
 */
class CommitmentsRunCommand extends ModuleCommand
{
    protected $signature = 'commitments:run';

    /** @var list<string> the name it had when commitments were recurring templates */
    protected $aliases = ['recurring:run'];

    protected $description = 'Lay out expected payments, move due commitments on and create their drafts';

    public function module(): Module
    {
        return Module::Commitments;
    }

    public function handle(RecordCashflow $cashflow, ExpectedPayments $expected, PaymentMatcher $matcher): int
    {
        $today = CarbonImmutable::today();
        // First the expected payments, while each commitment still stands at its due date.
        $expected->planAll();
        try {
            $matcher->run();
        } catch (\Throwable $e) {
            report($e);
        }

        foreach (Commitment::query()->where('is_active', true)->whereDate('next_date', '<=', $today->toDateString())->pluck('id') as $id) {
            try {
                DB::transaction(function () use ($id, $cashflow, $expected, $today) {
                    /** @var Commitment|null $c */
                    $c = Commitment::query()->with('creator')->whereKey($id)->lockForUpdate()->first();
                    // Changed or deleted while the run was busy with others.
                    if ($c === null || ! $c->is_active) {
                        return;
                    }
                    if ($c->creates_drafts) {
                        $this->draft($c, $cashflow, $expected, $today);
                    } else {
                        // Still "next" on its day; passed the day after.
                        Schedule::skipTo($c, $today);
                    }
                    // Past its end date: finished now, not on the next due run.
                    Schedule::finishIfPastEnd($c);
                    $c->save();
                    $this->info("#{$c->id} {$c->description}: next {$c->next_date->toDateString()}");
                });
            } catch (\Throwable $e) {
                // e.g. archived account or closed month: leave it for people to fix; carry on with the rest.
                if (! $e instanceof LedgerException) {
                    report($e);
                }
                $this->warn("#{$id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function draft(Commitment $c, RecordCashflow $cashflow, ExpectedPayments $expected, CarbonImmutable $today): void
    {
        $creator = $c->creator;
        if ($creator === null || ! $c->authorCanPost()) {
            throw new LedgerException('The commitment\'s author can no longer record entries in this entity.');
        }

        for ($i = 0; $i < 12 && ! $c->next_date->greaterThan($today) && ! Schedule::isPastEnd($c); $i++) {
            if (ExpectedPayments::bookedElsewhere($c, $c->next_date)) {
                Schedule::advance($c);

                continue;
            }
            $entry = $cashflow->handle($c->type === 'income' ? JournalType::Income : JournalType::Expense, [
                'entity_id' => $c->entity_id,
                'date' => $c->next_date->toDateString(),
                'money_account_id' => $c->money_account_id,
                'category_id' => $c->category_id,
                'amount' => Money::str(Money::of($c->amount)),
                'counterparty_id' => $c->counterparty_id,
                'description' => $c->description,
            ], $creator, false);
            // Whoever last changed the commitment counts as an editor of the draft (four eyes).
            if ($c->updated_by !== null && $c->updated_by !== $creator->id) {
                $entry->forceFill(['last_edited_by' => $c->updated_by])->save();
            }
            $c->last_entry_id = $entry->id;
            $expected->drafted($c, $c->next_date, $entry);
            Schedule::advance($c);
        }
    }
}
