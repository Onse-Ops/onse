<?php

namespace App\Http\Controllers\Pnl;

use App\Enums\JournalStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Money;
use App\Ledger\Reports\CancelledPairs;
use App\Ledger\Reports\Unbooked;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\PnlLine;
use App\Models\User;
use App\Pnl\PnlReport;
use App\Support\CurrentEntity;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * P&L views (PRD §8.3): entity or consolidated statement, entity matrix,
 * drill-down to journal lines and XLSX export. finance.view per entity;
 * consolidated views need global reports.consolidated; budget columns need
 * budget.view.
 */
class PnlController extends Controller
{
    public function __construct(private readonly PnlReport $report, private readonly Unbooked $unbooked) {}

    public function index(Request $request): Response
    {
        $q = $this->query($request);
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('pnl/index', [
            ...$this->filters($request, $q),
            'statement' => $this->report->statement($q['entities'], $q['from'], $q['to'], $q['currency'], $q['consolidated'], $q['budget']),
            // Not in the figures yet: unmatched wallet/bank movements and drafts.
            'unbooked' => $this->unbooked->summary($q['entities'], $user->access()->entityIdsWith(Permission::WalletsView), $q['from'], $q['to'], $q['currency'], $q['consolidated']),
        ]);
    }

    public function matrix(Request $request): Response
    {
        $q = $this->query($request, forceConsolidated: true);

        return Inertia::render('pnl/matrix', [
            ...$this->filters($request, $q),
            'matrix' => $this->report->matrix($q['entities'], $q['from'], $q['to'], $q['currency']),
        ]);
    }

    /** The journal lines behind one cell. */
    public function drill(Request $request): Response
    {
        $q = $this->query($request);
        $line = $request->query('line');
        $entityFilter = $request->integer('cell_entity') ?: null;
        $entities = $entityFilter ? $q['entities']->where('id', $entityFilter) : $q['entities'];
        abort_if($entities->isEmpty(), 403);
        // Corrected mistakes (an entry and its reversal in the same month) net to zero: leave both out.
        $hidden = CancelledPairs::within($q['from'], $q['to'], array_values($entities->pluck('id')->map(fn ($id) => (int) $id)->all()), sameMonth: true);

        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->join('entities as en', 'en.id', '=', 'e.entity_id')
            ->leftJoin('gl_accounts as p', 'p.id', '=', 'a.parent_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereIn('e.entity_id', $entities->pluck('id'))
            ->whereIn('a.type', ['revenue', 'expense'])
            ->whereDate('e.date', '>=', $q['from']->toDateString())
            ->whereDate('e.date', '<=', $q['to']->toDateString())
            ->when($hidden !== [], fn ($w) => $w->whereNotIn('e.id', $hidden))
            ->when($line === PnlReport::UNMAPPED, fn ($w) => $w->whereNull('a.pnl_line_id')->whereNull('p.pnl_line_id'))
            ->when($line !== PnlReport::UNMAPPED, fn ($w) => $w->whereRaw('coalesce(a.pnl_line_id, p.pnl_line_id) = ?', [(int) $line]))
            ->when($q['consolidated'] && ! $entityFilter, fn ($w) => $w->where('a.is_intercompany', false)->whereNull('a.counterpart_entity_id')
                ->where(fn ($x) => $x->whereNull('p.id')->orWhere('p.is_intercompany', false)))
            ->orderBy('e.date')->orderBy('e.id')
            ->limit(1001)
            ->get(['e.id as entry_id', 'e.number', 'e.date', 'e.description as entry_description', 'l.description', 'a.code', 'a.name as account', 'en.code as entity', 'en.functional_currency as currency', 'l.debit', 'l.credit']);

        // Same sign as the line: cost lines show costs as positive amounts.
        $lineType = $line === PnlReport::UNMAPPED ? 'revenue' : (PnlLine::query()->whereKey((int) $line)->value('type') ?? 'revenue');
        // Consolidated views are in the reporting currency: show each line converted too.
        $reporting = $q['consolidated'] ? $q['currency'] : null;

        return Inertia::render('pnl/drill', [
            ...$this->filters($request, $q),
            'line' => $line,
            'lineType' => $lineType,
            'reportingCurrency' => $reporting,
            'truncated' => $rows->count() > 1000,
            'rows' => $rows->take(1000)->map(function (object $r) use ($lineType, $reporting) {
                $date = CarbonImmutable::parse($r->date);
                $amount = Money::of((string) $r->credit)->minus((string) $r->debit);
                if ($lineType === 'expense') {
                    $amount = $amount->negated();
                }
                $converted = $reporting !== null ? $this->report->convertForMonth($amount, (string) $r->currency, $reporting, $date->format('Y-m')) : null;

                return [
                    'entryId' => (int) $r->entry_id,
                    'number' => $r->number,
                    'date' => $date->toDateString(),
                    'description' => $r->description ?: $r->entry_description,
                    'account' => "{$r->code} {$r->account}",
                    'entity' => $r->entity,
                    'currency' => $r->currency,
                    'amount' => Money::str($amount),
                    'converted' => $converted !== null ? Money::str($converted) : null,
                ];
            }),
            // After the rows: the rates their conversions used.
            'rates' => $reporting !== null ? $this->report->ratesUsed() : [],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $matrix = $request->query('view') === 'matrix';
        $q = $this->query($request, forceConsolidated: $matrix);
        $name = 'pnl-'.($q['consolidated'] ? 'holding' : $q['entities']->first()?->code).'-'.$q['from']->format('Y-m').'-'.$q['to']->format('Y-m').'.xlsx';

        return response()->streamDownload(function () use ($q, $matrix) {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $num = fn (?string $v) => $v === null ? '' : (float) $v; // spreadsheet cells only
            // Names are always text: "=…" must never become a formula.
            $text = fn (string $v) => new StringCell($v, null);

            if ($matrix) {
                $data = $this->report->matrix($q['entities'], $q['from'], $q['to'], $q['currency']);
                $writer->addRow(new Row([$text(__('P&L line')), ...array_map(fn ($c) => $text($c['label']), $data['columns'])]));
                foreach ($data['rows'] as $row) {
                    $writer->addRow(new Row([$text($row['name']), ...array_map(fn ($v) => Cell::fromValue($num($v)), $row['values'])]));
                }
            } else {
                $data = $this->report->statement($q['entities'], $q['from'], $q['to'], $q['currency'], $q['consolidated'], $q['budget']);
                $writer->addRow(Row::fromValues([__('P&L line'), __('Actual'), __('Budget'), __('Variance'), __('Variance %'), __('Prior year')]));
                foreach ($data['rows'] as $row) {
                    $writer->addRow(new Row([$text($row['name']), ...array_map(fn ($v) => Cell::fromValue($num($v)), [$row['actual'], $row['budget'], $row['variance'], $row['variancePct'], $row['prior']])]));
                }
            }
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues([__('Currency'), $q['currency'], __('Period'), $q['from']->toDateString().' – '.$q['to']->toDateString()]));
            if (! $matrix) {
                $this->exportUnbooked($writer, $q, $num, $text);
            }
            if ($data['rates'] !== []) {
                $writer->addRow(Row::fromValues([]));
                $writer->addRow(Row::fromValues([__('Month'), __('Currencies'), __('Rate'), __('Basis')]));
                foreach ($data['rates'] as $r) {
                    $writer->addRow(new Row([$text($r['month']), $text($r['from'].'/'.$r['to']), Cell::fromValue($num($r['rate'])), $text(self::basisLabel($r['basis'], $r['days']))]));
                }
            }
            $writer->close();
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * The "not in these figures yet" block, as on the page.
     *
     * @param  array<string, mixed>  $q
     */
    private function exportUnbooked(Writer $writer, array $q, \Closure $num, \Closure $text): void
    {
        /** @var User $user */
        $user = request()->user();
        $u = $this->unbooked->summary($q['entities'], $user->access()->entityIdsWith(Permission::WalletsView), $q['from'], $q['to'], $q['currency'], $q['consolidated']);
        if ($u['movements']['in']['count'] + $u['movements']['out']['count'] + $u['drafts']['count'] === 0) {
            return;
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(new Row([$text(__('Not in these figures yet')), $text(__('Count')), $text(__('Amount'))]));
        foreach ([[__('Unmatched payments').': '.__('Received'), $u['movements']['in']['count'], $u['movements']['in']['total']],
            [__('Unmatched payments').': '.__('Paid out'), $u['movements']['out']['count'], $u['movements']['out']['total']],
            [__('Draft transactions').': '.__('Income'), $u['drafts']['count'], $u['drafts']['income']],
            [__('Draft transactions').': '.__('Costs'), $u['drafts']['count'], $u['drafts']['costs']]] as [$label, $count, $amount]) {
            $writer->addRow(new Row([$text($label), Cell::fromValue($count), Cell::fromValue($num($amount))]));
        }
    }

    private static function basisLabel(string $basis, int $days): string
    {
        return $basis === 'average'
            ? __('Monthly average (:days days)', ['days' => $days])
            : __('Closing rate');
    }

    /**
     * @return array{entities: Collection<int, Entity>, consolidated: bool, from: CarbonImmutable, to: CarbonImmutable, currency: string, budget: BudgetVersion|true|null, chosen: BudgetVersion|null, year: int, month: int, mode: string, entityId: int|null}
     */
    private function query(Request $request, bool $forceConsolidated = false): array
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $year = max(2000, min(2100, $request->integer('year', (int) now()->format('Y'))));
        $month = max(1, min(12, $request->integer('month', (int) now()->format('n'))));
        $mode = $request->query('mode') === 'ytd' ? 'ytd' : 'month';

        $requested = $request->query('entity', $forceConsolidated ? 'all' : null);
        $entityId = $requested === 'all' ? null : ((int) $requested ?: CurrentEntity::id($request));
        $consolidated = $forceConsolidated || $entityId === null;

        if ($consolidated) {
            if (! $user->can(Permission::ReportsConsolidated->value)) {
                // Without the consolidated view: fall back to one visible entity.
                abort_if($forceConsolidated, 403);
                $entityId = Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->value('id');
                abort_if($entityId === null, 403);
                $consolidated = false;
            }
        }

        if ($consolidated) {
            // Only entities the viewer may see, even with the consolidated view.
            $entities = Entity::query()->accessibleBy($user, Permission::FinanceView)->where('status', '!=', 'liquidated')->orderBy('code')->get();
            $currency = Settings::reportingCurrency();
            $fyStart = 1;
        } else {
            $entity = Entity::query()->whereKey($entityId)->firstOrFail();
            Gate::authorize(Permission::FinanceView->value, $entity);
            $entities = collect([$entity]);
            $currency = $entity->functional_currency;
            $fyStart = max(1, (int) $entity->fiscal_year_start_month);
        }

        $periodEnd = CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay();
        $from = $mode === 'month'
            ? $periodEnd->startOfMonth()
            : CarbonImmutable::create($month >= $fyStart ? $year : $year - 1, $fyStart, 1)->startOfDay();

        $canBudget = $consolidated ? $user->can(Permission::BudgetView->value) : $user->can(Permission::BudgetView->value, $entities->first());
        // A version the user chose, else each entity's fiscal-year budget.
        $chosen = $canBudget && $request->filled('version') ? BudgetVersion::query()->whereKey($request->integer('version'))->first() : null;
        $budget = $canBudget ? ($chosen ?? true) : null;

        return ['entities' => $entities, 'consolidated' => $consolidated, 'from' => $from, 'to' => $periodEnd, 'currency' => $currency, 'budget' => $budget, 'chosen' => $chosen, 'year' => $year, 'month' => $month, 'mode' => $mode, 'entityId' => $consolidated ? null : $entities->first()?->id];
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function filters(Request $request, array $q): array
    {
        /** @var User $user */
        $user = $request->user();

        return [
            'filters' => [
                'entity' => $q['entityId'] ?? 'all',
                'year' => $q['year'],
                'month' => $q['month'],
                'mode' => $q['mode'],
                'version' => $q['chosen']?->id,
                'from' => $q['from']->toDateString(),
                'to' => $q['to']->toDateString(),
            ],
            'entities' => Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code', 'name']),
            'versions' => $user->access()->canAnywhere(Permission::BudgetView)
                ? BudgetVersion::query()->orderByDesc('year')->orderByDesc('id')->get(['id', 'year', 'name', 'status'])
                : [],
            'canConsolidate' => $user->can(Permission::ReportsConsolidated->value),
        ];
    }
}
