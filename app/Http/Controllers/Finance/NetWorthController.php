<?php

namespace App\Http\Controllers\Finance;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\RecordValue;
use App\Ledger\Reports\NetWorth;
use App\Ledger\Reports\ReportScope;
use App\Ledger\Things;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\User;
use App\Support\CsvDownload;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What is owned and owed by month, and the form that says what a thing is worth. */
class NetWorthController extends Controller
{
    private const PERIODS = [12, 24, 60];

    public function index(Request $request, NetWorth $report): Response|StreamedResponse
    {
        $scope = ReportScope::from($request);
        /** @var User $user */
        $user = $request->user();
        $months = (int) $request->query('months', '12');
        $months = in_array($months, self::PERIODS, true) ? $months : 12;
        $data = $report->build($scope, $months);

        if ($request->query('format') === 'csv') {
            return CsvDownload::stream('net-worth-'.($scope->consolidated ? 'holding' : $scope->entities->first()?->code)."-{$data['asOf']}.csv", $this->csv($data));
        }

        return Inertia::render('finance/reports/net-worth', [
            'entities' => Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code', 'name']),
            'canConsolidate' => $user->can(Permission::ReportsConsolidated->value),
            'currency' => $scope->currency,
            'report' => $data,
            'filters' => ['entity' => $scope->entityId ?? 'all', 'months' => $months],
            'form' => $this->form($user, $scope),
        ]);
    }

    public function store(Request $request, RecordValue $values): RedirectResponse
    {
        $request->validate(['entity_id' => ['required', 'integer', 'exists:entities,id']]);
        $entity = Entity::query()->whereKey($request->integer('entity_id'))->firstOrFail();
        Gate::authorize(Permission::FinancePost->value, $entity);
        $data = $request->validate([
            'account_id' => ['nullable', 'integer'],
            'kind_id' => ['nullable', 'required_without:account_id', 'integer'],
            'name' => ['nullable', 'required_without:account_id', 'string', 'max:255'],
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required'],
            'currency' => ['nullable', 'string', Rule::exists('currencies', 'code')->where('is_active', true)],
            'rate' => ['nullable'],
            'start' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        try {
            $entry = $values->handle($entity, $data, $user);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $entry->isPosted() ? __('Value updated.') : __('Saved as a draft: it is above the approval limit, approvers were notified.')]);

        return back();
    }

    /**
     * What can be updated or added in the companies shown, or null when the
     * user may not record anything there.
     *
     * @return array<string, mixed>|null
     */
    private function form(User $user, ReportScope $scope): ?array
    {
        $entities = Entity::query()->accessibleBy($user, Permission::FinancePost)->selectable()->whereIn('id', $scope->ids())->orderBy('code')->get();
        if ($entities->isEmpty()) {
            return null;
        }
        $ids = array_values($entities->map(fn (Entity $e) => $e->id)->all());
        $things = Things::of($ids)->with('parent:id,name')->withExists(['lines as booked' => Things::standing(...)])->orderBy('code')->get();
        $values = Things::values(array_values($things->map(fn (GlAccount $a) => $a->id)->all()), CarbonImmutable::today());
        $stated = Things::updates($ids)->get(['id', 'meta'])->map(fn ($e) => (int) ($e->meta['account_id'] ?? 0))->flip();
        $side = fn (GlAccount $a) => $a->type === AccountType::Asset ? 'owned' : 'owed';

        return [
            'entities' => $entities->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'currency' => $e->functional_currency])->values(),
            'things' => $things->map(fn (GlAccount $a) => [
                'id' => $a->id,
                'entityId' => $a->entity_id,
                'name' => $a->name,
                'kind' => $a->parent?->name,
                'side' => $side($a),
                'value' => Money::str($values[$a->id] ?? BigDecimal::zero()),
                // Entries, but no value stated yet: ask where the difference comes from.
                'askStart' => (bool) $a->getAttribute('booked') && ! $stated->has($a->id),
            ])->values(),
            'kinds' => Things::kinds($ids)->orderBy('code')->get()->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'name' => $a->name, 'side' => $side($a)])->values(),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->pluck('code'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<list<mixed>>
     */
    private function csv(array $data): array
    {
        $rows = [[__('Month'), __('Owned').' '.$data['currency'], __('Owed').' '.$data['currency'], __('Net worth').' '.$data['currency'], __('Change'), __('In the books'), __('Exchange differences')]];
        foreach ($data['months'] as $m) {
            $rows[] = [$m['month'], $m['owned'], $m['owed'], $m['net'], $m['change'], $m['books'], $m['rates']];
        }
        $rows[] = [];
        $rows[] = [__('Section'), __('Item'), __('Entity'), __('Currency'), __('Amount held'), __('Value').' '.$data['currency']];
        foreach ($data['items'] as $i) {
            $rows[] = [$i['side'] === 'owned' ? __('Owned') : __('Owed'), $i['name'], $i['entity'], $i['currency'], $i['native'], $i['value']];
        }

        return $rows;
    }
}
