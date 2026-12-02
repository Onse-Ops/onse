<?php

namespace App\Http\Controllers\Finance;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Models\Entity;
use App\Models\RecurringTemplate;
use App\Models\User;
use App\Support\FinanceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Recurring templates (finance.post per entity). */
class RecurringController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $templates = RecurringTemplate::query()->with(['entity:id,code', 'moneyAccount:id,name,currency_code', 'category:id,code,name', 'creator:id,name'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id'))
            ->orderByDesc('is_active')->orderBy('next_date')->get();

        return Inertia::render('finance/recurring', [
            'templates' => $templates->map(fn (RecurringTemplate $t) => [
                'id' => $t->id, 'entityId' => $t->entity_id, 'entity' => $t->entity->code, 'type' => $t->type,
                'moneyAccountId' => $t->money_account_id, 'account' => $t->moneyAccount->name, 'currency' => $t->moneyAccount->currency_code,
                'categoryId' => $t->category_id, 'category' => "{$t->category->code} {$t->category->name}", 'counterpartyId' => $t->counterparty_id,
                'amount' => Money::str(Money::of($t->amount)), 'description' => $t->description, 'everyMonths' => $t->every_months,
                'nextDate' => $t->next_date->toDateString(), 'endDate' => $t->end_date?->toDateString(), 'isActive' => $t->is_active,
                'finished' => ! $t->is_active && $t->end_date !== null && $t->next_date->greaterThan($t->end_date),
                'lastEntryId' => $t->last_entry_id, 'createdBy' => $t->creator?->name,
                'canManage' => $user->can(Permission::FinancePost->value, $t->entity_id),
            ]),
            ...FinanceContext::formOptions($user, $templates->pluck('entity_id')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $template = new RecurringTemplate($data);
        $template->created_by = $request->user()?->id;
        $template->updated_by = $request->user()?->id;
        $template->anchor_date = $template->next_date;
        $template->occurrences = 0;
        $this->finishIfPastEnd($template);
        $template->save();

        return back();
    }

    public function update(Request $request, RecurringTemplate $template): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $template->entity_id);
        // A template stays in its entity; accounts are checked against it.
        $request->merge(['entity_id' => $template->entity_id]);
        $data = $this->validated($request);
        $wasActive = $template->is_active;
        $template->fill($data);
        if ($template->isDirty('next_date')) {
            // A date the user chose is the new anchor.
            $template->anchor_date = $template->next_date;
            $template->occurrences = 0;
        } elseif ($template->isDirty('every_months')) {
            $this->reanchor($template);
        }
        if (! $wasActive && $template->is_active && ! $template->isDirty('next_date')) {
            // Resuming: no drafts for the paused months — continue from today.
            $this->skipToToday($template);
        }
        $this->finishIfPastEnd($template);
        $template->updated_by = $request->user()?->id;
        $template->save();

        return back();
    }

    /**
     * New interval, same day of month: a month-end template (31st) stays at
     * month end. Finds an earlier date on the original day from which the new
     * interval reaches the current next date (Aug 31 + 6 months = Feb 28, so
     * quarterly continues May 31); otherwise the next date is the anchor.
     */
    private function reanchor(RecurringTemplate $t): void
    {
        $day = ($t->anchor_date ?? $t->next_date)->day;
        $months = max(1, $t->every_months);
        $next = $t->next_date;
        for ($k = 1; $k <= 12; $k++) {
            $month = $next->startOfMonth()->subMonths($k * $months);
            if ($month->daysInMonth < $day) {
                continue;
            }
            $anchor = $month->setDay($day);
            if ($anchor->addMonthsNoOverflow($k * $months)->isSameDay($next)) {
                [$t->anchor_date, $t->occurrences] = [$anchor, $k];

                return;
            }
        }
        [$t->anchor_date, $t->occurrences] = [$next, 0];
    }

    /** Move to the first occurrence on or after today, on the same schedule. */
    private function skipToToday(RecurringTemplate $t): void
    {
        $today = CarbonImmutable::today();
        $anchor = $t->anchor_date ?? $t->next_date;
        $t->anchor_date = $anchor;
        while ($t->next_date->lessThan($today)) {
            $t->occurrences++;
            $t->next_date = $anchor->addMonthsNoOverflow($t->occurrences * max(1, $t->every_months));
        }
    }

    private function finishIfPastEnd(RecurringTemplate $t): void
    {
        if ($t->end_date !== null && $t->next_date->greaterThan($t->end_date)) {
            $t->is_active = false;
        }
    }

    public function destroy(RecurringTemplate $template): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $template->entity_id);
        $template->delete();

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'type' => ['required', Rule::in(['expense', 'income'])],
            'money_account_id' => ['required', 'integer'],
            'category_id' => ['required', 'integer'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'amount' => ['required', 'string', 'max:40'],
            'description' => ['required', 'string', 'max:255'],
            'every_months' => ['required', Rule::in([1, 3, 6, 12])],
            'next_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:next_date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $entity = Entity::query()->whereKey($data['entity_id'])->firstOrFail();
        Gate::authorize(Permission::FinancePost->value, $entity);
        $support = app(OperationSupport::class);

        try {
            $account = $support->moneyAccount($data['money_account_id'], $entity, 'money_account_id');
            $support->category($data['category_id'], $entity, $data['type'] === 'income' ? AccountType::Revenue : AccountType::Expense);
            $data['amount'] = Money::str($support->positiveAmount($data['amount'], 'amount', $account->currency_code));
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        return $data;
    }
}
