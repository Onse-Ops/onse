<?php

namespace App\Http\Controllers\Pnl;

use App\Enums\EntityStatus;
use App\Enums\JournalStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Money;
use App\Ledger\Reports\CancelledPairs;
use App\Ledger\Reports\Funding;
use App\Ledger\Reports\ReportScope;
use App\Ledger\Reports\Unbooked;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\PnlLine;
use App\Models\User;
use App\Pnl\PnlReport;
use App\Support\CurrentEntity;
use App\Support\Pdf\SafePdf;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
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
    public function __construct(private readonly PnlReport $report, private readonly Unbooked $unbooked, private readonly Funding $funding) {}

    /**
     * Owners' money, loans and the like over the period and the prior year:
     * money in that never shows in the P&L.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function financing(array $q): array
    {
        [$priorFrom, $priorTo] = PnlReport::priorPeriod($q['from'], $q['to']);

        return $this->funding->financing(ReportScope::of($q['entities']->toBase(), $q['consolidated'], $q['currency']), $q['from'], $q['to'], $priorFrom, $priorTo);
    }

    public function index(Request $request): Response
    {
        $q = $this->query($request);
        /** @var User $user */
        $user = $request->user();

        $statement = $this->report->statement($q['entities'], $q['from'], $q['to'], $q['currency'], $q['consolidated'], $q['budget']);
        // Not in the figures yet: unmatched wallet/bank movements and drafts.
        $unbooked = $this->unbooked->summary($q['entities'], $user->access()->entityIdsWith(Permission::WalletsView), $q['from'], $q['to'], $q['currency'], $q['consolidated']);
        $statement['rates'] = self::mergeRates($statement['rates'], $unbooked['rates']);
        $financing = $this->financing($q);
        $statement['missingRates'] = array_values(array_unique([...$statement['missingRates'], ...$financing['missingRates']]));

        return Inertia::render('pnl/index', [
            ...$this->filters($request, $q),
            'statement' => $statement,
            'unbooked' => $unbooked,
            'financing' => $financing,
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

    /**
     * Download what the page shows — statement or matrix, what is not in the
     * figures yet, the rates used — as Excel, CSV or PDF.
     */
    public function export(Request $request): StreamedResponse|HttpResponse
    {
        $matrix = $request->query('view') === 'matrix';
        $format = match ($request->query('format')) {
            'csv' => 'csv',
            'pdf' => 'pdf',
            default => 'xlsx',
        };
        $q = $this->query($request, forceConsolidated: $matrix);
        /** @var User $user */
        $user = $request->user();
        $name = 'pnl-'.($q['consolidated'] ? 'holding' : $q['entities']->first()?->code).'-'.$q['from']->format('Y-m').'-'.$q['to']->format('Y-m').'.'.$format;

        $data = $matrix
            ? $this->report->matrix($q['entities'], $q['from'], $q['to'], $q['currency'])
            : $this->report->statement($q['entities'], $q['from'], $q['to'], $q['currency'], $q['consolidated'], $q['budget']);
        $unbooked = $this->unbooked->summary($q['entities'], $user->access()->entityIdsWith(Permission::WalletsView), $q['from'], $q['to'], $q['currency'], $q['consolidated']);
        $data['rates'] = self::mergeRates($data['rates'], $unbooked['rates']);
        $financing = $matrix ? null : $this->financing($q);

        if ($format === 'pdf') {
            $pdf = SafePdf::view('pnl.report', [
                'matrix' => $matrix,
                'data' => $data,
                'unbooked' => $unbooked,
                'financing' => $financing,
                'financingLabels' => self::financingLabels(),
                'consolidated' => $q['consolidated'],
                'entities' => $q['entities'],
                'from' => $q['from'],
                'to' => $q['to'],
                'basis' => fn (array $r) => self::basisLabel($r['basis'], $r['days']),
            ])->setPaper('a4', $matrix ? 'landscape' : 'portrait')->output();

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'X-Content-Type-Options' => 'nosniff']);
        }

        $rows = $this->exportRows($matrix, $data, $unbooked, $q, $financing);

        return response()->streamDownload(function () use ($rows, $format) {
            $writer = $format === 'csv' ? new CsvWriter : new Writer;
            $writer->openToFile('php://output');
            foreach ($rows as $cells) {
                $writer->addRow(new Row(array_map(fn ($v) => self::cell($v, $format === 'csv'), $cells)));
            }
            $writer->close();
        }, $name, ['Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * The export as rows: text is a string, figures a BigDecimal or int.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $unbooked
     * @param  array<string, mixed>  $q
     * @param  array<string, mixed>|null  $financing
     * @return list<list<string|BigDecimal|int|null>>
     */
    private function exportRows(bool $matrix, array $data, array $unbooked, array $q, ?array $financing = null): array
    {
        $dec = fn (mixed $v): ?BigDecimal => $v === null ? null : Money::of((string) $v);
        $out = [];
        if ($matrix) {
            $head = [__('P&L line')];
            foreach ($data['columns'] as $c) {
                $head[] = (string) $c['label'];
            }
            $out[] = $head;
            foreach ($data['rows'] as $row) {
                $cells = [(string) $row['name']];
                foreach ($row['values'] as $v) {
                    $cells[] = $dec($v);
                }
                $out[] = $cells;
            }
        } else {
            $out[] = [__('P&L line'), __('Actual'), __('Budget'), __('Variance'), __('Variance %'), __('Prior year')];
            foreach ($data['rows'] as $row) {
                $out[] = [(string) $row['name'], $dec($row['actual']), $dec($row['budget']), $dec($row['variance']), $dec($row['variancePct']), $dec($row['prior'])];
            }
        }
        $out[] = [];
        $out[] = [__('Currency'), (string) $q['currency'], __('Period'), $q['from']->toDateString().' – '.$q['to']->toDateString()];
        $out[] = [__('Costs are shown as positive numbers; subtotals are the result. Consolidated figures leave out intercompany revenue and costs.')];

        if ($financing !== null && $financing['groups'] !== []) {
            $labels = self::financingLabels();
            $out[] = [];
            $out[] = [__('Financing (not in the P&L)'), __('Actual'), null, null, null, __('Prior year')];
            foreach ($financing['groups'] as $g) {
                $out[] = [$labels[$g['key']], $dec($g['actual']), null, null, null, $dec($g['prior'])];
                foreach ($g['items'] as $i) {
                    $out[] = ['  '.trim($i['code'].' '.$i['name']), $dec($i['actual']), null, null, null, $dec($i['prior'])];
                }
            }
            $out[] = [__('Total financing'), $dec($financing['actual']), null, null, null, $dec($financing['prior'])];
        }

        $in = $unbooked['movements']['in'];
        $paid = $unbooked['movements']['out'];
        $drafts = $unbooked['drafts'];
        if ($in['count'] + $paid['count'] + $drafts['count'] > 0) {
            $out[] = [];
            $out[] = [__('Not in these figures yet'), __('Count'), __('Amount')];
            $out[] = [__('Unmatched payments').': '.__('Received'), $in['count'], $dec($in['total'])];
            $out[] = [__('Unmatched payments').': '.__('Paid out'), $paid['count'], $dec($paid['total'])];
            $out[] = [__('Unmatched payments').': '.__('Net'), null, $dec($unbooked['net'])];
            $out[] = [__('Draft transactions').': '.__('Income'), $drafts['count'], $dec($drafts['income'])];
            $out[] = [__('Draft transactions').': '.__('Costs'), $drafts['count'], $dec($drafts['costs'])];
            $out[] = [__('Draft transactions').': '.__('Effect on the result'), null, $dec($drafts['result'])];
        }

        $missing = array_values(array_unique([...$data['missingRates'], ...$unbooked['missingRates'], ...($financing['missingRates'] ?? [])]));
        if ($missing !== []) {
            $out[] = [];
            $out[] = [__('Missing exchange rates (left out): :rates', ['rates' => implode(', ', $missing)])];
        }
        if ($data['rates'] !== []) {
            $out[] = [];
            $out[] = [__('Month'), __('Currencies'), __('Rate'), __('Basis')];
            foreach ($data['rates'] as $r) {
                $out[] = [(string) $r['month'], $r['from'].'/'.$r['to'], $dec($r['rate']), self::basisLabel($r['basis'], $r['days'])];
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function financingLabels(): array
    {
        return [
            'owners' => __("Owners' money"),
            'loans' => __('Loans'),
            'people' => __('Paid by people from their own money'),
            'opening' => __('Opening balances'),
        ];
    }

    /** Text stays text ("=…" never becomes a formula); figures are numbers, exact in CSV. */
    private static function cell(string|BigDecimal|int|null $value, bool $csv): Cell
    {
        return match (true) {
            $value === null => new StringCell('', null),
            is_int($value) => Cell::fromValue($value),
            $value instanceof BigDecimal => $csv ? new StringCell(Money::str($value), null) : Cell::fromValue($value->toFloat()),
            $csv && preg_match('/^[=+\-@\t\r]/', $value) === 1 => new StringCell("'".$value, null),
            default => new StringCell($value, null),
        };
    }

    /**
     * Every rate a page converted with, once, by month then pair.
     *
     * @param  list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>  $a
     * @param  list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>  $b
     * @return list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>
     */
    private static function mergeRates(array $a, array $b): array
    {
        $all = [];
        foreach ([...$a, ...$b] as $r) {
            $all["{$r['month']} {$r['from']}>{$r['to']}"] ??= $r;
        }
        ksort($all);

        return array_values($all);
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

        if ($consolidated) {
            // Liquidated entities are left out; dormant ones count only where
            // they have entries (this period or the prior year it is compared with).
            $booked = JournalEntry::query()->where('status', JournalStatus::Posted)
                ->whereIn('entity_id', $entities->reject(fn (Entity $e) => $e->status === EntityStatus::Active)->pluck('id'))
                ->whereDate('date', '>=', $from->subYear())->whereDate('date', '<=', $periodEnd)
                ->distinct()->pluck('entity_id')->all();
            $entities = $entities->filter(fn (Entity $e) => $e->status === EntityStatus::Active || in_array($e->id, $booked, true))->values();
        }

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
