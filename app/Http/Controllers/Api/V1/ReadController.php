<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Ledger\Reports\Balances;
use App\Mcp\Support\Resolve;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Pnl\PnlReport;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read endpoints of the REST API (docs/api.md). */
class ReadController extends ApiController
{
    public function me(Request $request): JsonResponse
    {
        $integration = $this->integration($request);
        $token = $this->actor($request)->currentAccessToken();

        return response()->json([
            'name' => $integration->name,
            'abilities' => $integration->abilities,
            'entities' => $integration->entityIds() === null ? 'all' : Entity::query()->whereKey($integration->entityIds())->orderBy('code')->pluck('code'),
            'token_expires_at' => $token->expires_at?->toIso8601String(),
        ]);
    }

    public function entities(Request $request): JsonResponse
    {
        $entities = Entity::query()->accessibleBy($this->actor($request), Permission::EntitiesView)->orderBy('code')->get();

        return response()->json(['data' => $entities->map(fn (Entity $e) => [
            'id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'status' => $e->status,
            'functional_currency' => $e->functional_currency, 'fiscal_year_start_month' => (int) $e->fiscal_year_start_month,
        ])->values()]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $ids = $this->entityIds($request, Permission::FinanceView);
        $accounts = MoneyAccount::query()->active()->with('entity:id,code')->whereIn('entity_id', $ids)->orderBy('entity_id')->orderBy('name')->get();

        return response()->json(['data' => $accounts->map(fn (MoneyAccount $m) => [
            'id' => $m->id, 'entity' => $m->entity->code, 'name' => $m->name, 'type' => $m->type->value,
            'currency' => $m->currency_code, 'institution' => $m->institution, 'identifier' => $m->identifier,
        ])->values()]);
    }

    public function categories(Request $request): JsonResponse
    {
        $request->validate(['entity' => ['required']]);
        $entity = Resolve::entity($this->actor($request), $request->input('entity'), Permission::FinanceView);
        // Each account once: `use` says which side of a transaction it fits
        // (balance-sheet accounts such as owner contributions fit both).
        $rows = GlAccount::query()->where('entity_id', $entity->id)
            ->where(fn ($q) => $q->where(fn ($e) => $e->categories(AccountType::Expense))->orWhere(fn ($r) => $r->categories(AccountType::Revenue)))
            ->orderedForPicker()->get(['id', 'code', 'name', 'type'])
            ->map(fn (GlAccount $a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'type' => match ($a->type) {
                    AccountType::Expense => 'expense',
                    AccountType::Revenue => 'income',
                    default => 'balance_sheet',
                },
                'account_type' => $a->type->value,
            ])->values();

        return response()->json(['entity' => $entity->code, 'data' => $rows]);
    }

    public function balances(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $ids = $this->entityIds($request, Permission::FinanceView);
        $date = isset($data['date']) ? CarbonImmutable::parse($data['date']) : CarbonImmutable::today();
        $accounts = MoneyAccount::query()->active()->with('entity:id,code,functional_currency')->whereIn('entity_id', $ids)->orderBy('entity_id')->orderBy('name')->get();
        $currency = Settings::reportingCurrency();
        $balances = app(Balances::class)->forAccounts($accounts, $date, $currency);

        return response()->json([
            'date' => $date->toDateString(),
            'reporting_currency' => $currency,
            'data' => $accounts->map(fn (MoneyAccount $m) => [
                'account_id' => $m->id, 'entity' => $m->entity->code, 'name' => $m->name, 'currency' => $m->currency_code,
                'balance' => $balances[$m->id]['native'] ?? '0',
                'functional_currency' => $m->entity->functional_currency,
                'functional' => $balances[$m->id]['functional'] ?? '0',
                'reporting' => $balances[$m->id]['reporting'] ?? null,
            ])->values(),
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'in:draft,posted'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $ids = $this->entityIds($request, Permission::FinanceView);

        $page = JournalEntry::query()->with(['entity:id,code,functional_currency', 'lines.account:id,code,name', 'lines.counterparty:id,name'])
            ->whereIn('entity_id', $ids)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('date')->orderByDesc('id')
            ->cursorPaginate((int) ($data['limit'] ?? 50))->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (JournalEntry $e) => [
                'id' => $e->id, 'number' => $e->number, 'entity' => $e->entity->code, 'date' => $e->date->toDateString(),
                'type' => $e->type->value, 'status' => $e->status->value, 'description' => $e->description,
                'counterparty' => $e->lines->first(fn (JournalLine $l) => $l->counterparty !== null)?->counterparty?->name,
                'source' => is_array($e->meta) ? ($e->meta['source'] ?? null) : null,
                'currency' => $e->entity->functional_currency,
                'total' => self::num($e->lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit), BigDecimal::zero())),
                'lines' => $e->lines->map(fn (JournalLine $l) => [
                    'account_code' => $l->account->code, 'account' => $l->account->name,
                    'debit' => self::num($l->debit), 'credit' => self::num($l->credit),
                    'amount' => self::num($l->amount), 'currency' => $l->currency_code,
                    'counterparty' => $l->counterparty?->name, 'description' => $l->description,
                ])->values(),
            ])->values(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function pnl(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $data = $request->validate([
            'entity' => ['required'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'mode' => ['nullable', 'in:month,ytd'],
        ]);
        $consolidated = $data['entity'] === 'all';
        if ($consolidated) {
            abort_unless($user->can(Permission::ReportsConsolidated->value), 403, __('This integration can only read the P&L of single entities.'));
            $entities = Entity::query()->accessibleBy($user, Permission::FinanceView)->where('status', '!=', 'liquidated')->get();
            $currency = Settings::reportingCurrency();
            $fyStart = 1;
        } else {
            $entity = Resolve::entity($user, $data['entity'], Permission::FinanceView);
            $entities = collect([$entity]);
            $currency = $entity->functional_currency;
            $fyStart = max(1, (int) $entity->fiscal_year_start_month);
        }
        $to = CarbonImmutable::create((int) $data['year'], (int) $data['month'], 1)->endOfMonth()->startOfDay();
        $from = ($data['mode'] ?? 'month') === 'ytd'
            ? CarbonImmutable::create(PnlReport::fiscalYear($fyStart, $to), $fyStart, 1)->startOfDay()
            : $to->startOfMonth();
        $budgetIds = $user->access()->entityIdsWith(Permission::BudgetView);
        $withBudget = $budgetIds === null || $entities->pluck('id')->diff($budgetIds)->isEmpty();
        $statement = app(PnlReport::class)->statement($entities, $from, $to, $currency, $consolidated, $withBudget ? true : null);

        return response()->json([
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $currency, 'consolidated' => $consolidated,
            'rows' => array_map(fn (array $r) => array_intersect_key($r, array_flip(['code', 'name', 'kind', 'actual', 'budget', 'variance', 'variancePct', 'prior'])), $statement['rows']),
            'rates' => $statement['rates'],
            'missing_rates' => $statement['missingRates'],
            'unmapped_accounts' => $statement['unmappedAccounts'],
        ]);
    }
}
