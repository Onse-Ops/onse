<?php

namespace App\Http\Controllers\Finance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\FinanceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Month-end close. Locking needs finance.period_close; reopening a closed
 * month is an owner decision (PRD §5.1) and is audited.
 */
class PeriodController extends Controller
{
    public function index(Request $request): Response
    {
        $entity = FinanceContext::entity($request, Permission::FinanceView);
        /** @var User $user */
        $user = $request->user();
        $year = max(2000, min(2100, $request->integer('year') ?: (int) now()->format('Y')));

        $periods = AccountingPeriod::query()->with('locker:id,name')->where('entity_id', $entity->id)
            ->whereYear('month', $year)->get()->keyBy(fn ($p) => $p->month->format('n'));

        // status → month → count, for one entity-year (small).
        $counts = JournalEntry::query()->where('entity_id', $entity->id)->whereYear('date', $year)
            ->get(['date', 'status'])
            ->groupBy(fn (JournalEntry $e) => $e->status->value.'-'.$e->date->format('n'))
            ->map->count();

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $period = $periods->get((string) $m);
            $months[] = [
                'month' => sprintf('%04d-%02d', $year, $m),
                'locked' => $period?->locked_at !== null,
                'lockedAt' => $period?->locked_at?->toIso8601String(),
                'lockedBy' => $period?->locker?->name,
                'posted' => (int) $counts->get("posted-$m", 0),
                'drafts' => (int) $counts->get("draft-$m", 0),
            ];
        }

        return Inertia::render('finance/periods', [
            'entity' => ['id' => $entity->id, 'code' => $entity->code, 'name' => $entity->name],
            'entities' => FinanceContext::entities($user, Permission::FinanceView)->map->only(['id', 'code', 'name'])->values(),
            'year' => $year,
            'months' => $months,
            'canLock' => $user->can(Permission::FinancePeriodClose->value, $entity),
            'canUnlock' => $user->access()->isOwner,
        ]);
    }

    public function lock(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::FinancePeriodClose->value, $entity);
        $month = $this->month($request);

        // Same row lock as Ledger::post, so a posting cannot slip in while the
        // month is being closed.
        DB::transaction(function () use ($entity, $month, $request) {
            Entity::query()->whereKey($entity->id)->lock(Entity::BOOKS_LOCK)->first();

            $period = AccountingPeriod::query()->where('entity_id', $entity->id)->whereDate('month', $month->toDateString())->first()
            ?? new AccountingPeriod(['entity_id' => $entity->id, 'month' => $month->toDateString()]);
            $period->forceFill(['locked_at' => now(), 'locked_by' => $request->user()->id])->save();
        });

        activity('finance')->performedOn($entity)->event('period_locked')->withProperties(['month' => $month->format('Y-m')])->log('period_locked');
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':month closed.', ['month' => $month->format('Y-m')])]);

        return back();
    }

    public function unlock(Request $request, Entity $entity): RedirectResponse
    {
        abort_unless($request->user()->access()->isOwner, 403, __('Only an owner can reopen a closed month.'));
        $month = $this->month($request);

        AccountingPeriod::query()->where('entity_id', $entity->id)->whereDate('month', $month->toDateString())
            ->update(['locked_at' => null, 'locked_by' => null]);

        activity('finance')->performedOn($entity)->event('period_unlocked')->withProperties(['month' => $month->format('Y-m')])->log('period_unlocked');
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':month reopened.', ['month' => $month->format('Y-m')])]);

        return back();
    }

    private function month(Request $request): CarbonImmutable
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);

        return CarbonImmutable::createFromFormat('!Y-m', $data['month'])->startOfMonth();
    }
}
