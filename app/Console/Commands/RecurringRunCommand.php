<?php

namespace App\Console\Commands;

use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\RecordCashflow;
use App\Models\RecurringTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily: drafts every recurring template that is due (PRD §5.4). Drafts are
 * reviewed and posted by people; a missed run catches up (max 12 at once).
 */
class RecurringRunCommand extends Command
{
    protected $signature = 'recurring:run';

    protected $description = 'Create drafts from due recurring templates';

    public function handle(RecordCashflow $cashflow): int
    {
        $today = CarbonImmutable::today();

        foreach (RecurringTemplate::query()->with('creator')->where('is_active', true)->whereDate('next_date', '<=', $today->toDateString())->get() as $template) {
            try {
                DB::transaction(function () use ($template, $cashflow, $today) {
                    /** @var RecurringTemplate $t */
                    $t = RecurringTemplate::query()->with('creator')->whereKey($template->id)->lockForUpdate()->firstOrFail();
                    $creator = $t->creator;
                    if ($creator === null || ! $creator->is_active || ! $creator->can(Permission::FinancePost->value, $t->entity_id)) {
                        throw new LedgerException('The template\'s author can no longer record entries in this entity.');
                    }
                    $anchor = $t->anchor_date ?? $t->next_date;

                    for ($i = 0; $i < 12 && $t->is_active && ! $t->next_date->greaterThan($today); $i++) {
                        if ($t->end_date !== null && $t->next_date->greaterThan($t->end_date)) {
                            $t->is_active = false;
                            break;
                        }
                        $entry = $cashflow->handle($t->type === 'income' ? JournalType::Income : JournalType::Expense, [
                            'entity_id' => $t->entity_id,
                            'date' => $t->next_date->toDateString(),
                            'money_account_id' => $t->money_account_id,
                            'category_id' => $t->category_id,
                            'amount' => Money::str(Money::of($t->amount)),
                            'counterparty_id' => $t->counterparty_id,
                            'description' => $t->description,
                        ], $creator, false);
                        // Whoever last changed the template counts as an editor of the draft (four eyes).
                        if ($t->updated_by !== null && $t->updated_by !== $creator->id) {
                            $entry->forceFill(['last_edited_by' => $t->updated_by])->save();
                        }
                        $t->last_entry_id = $entry->id;
                        $t->occurrences++;
                        $t->anchor_date = $anchor;
                        // anchor + n × interval: Jan 31 → Feb 28 → Mar 31, no drift.
                        $t->next_date = $anchor->addMonthsNoOverflow($t->occurrences * max(1, $t->every_months));
                    }
                    // Past its end date: finished now, not on the next due run.
                    if ($t->end_date !== null && $t->next_date->greaterThan($t->end_date)) {
                        $t->is_active = false;
                    }
                    $t->save();
                    $this->info("#{$t->id} {$t->description}: next {$t->next_date->toDateString()}");
                });
            } catch (\Throwable $e) {
                // e.g. archived account or closed month: leave it for people to fix; carry on with the rest.
                if (! $e instanceof LedgerException) {
                    report($e);
                }
                $this->warn("#{$template->id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
