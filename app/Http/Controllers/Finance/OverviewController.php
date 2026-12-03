<?php

namespace App\Http\Controllers\Finance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Reports\CategoryTree;
use App\Ledger\Reports\Debts;
use App\Ledger\Reports\Forecast;
use App\Ledger\Reports\Funding;
use App\Ledger\Reports\LedgerTotals;
use App\Ledger\Reports\ReportScope;
use App\Models\Entity;
use App\Models\User;
use App\Support\CsvDownload;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Overview reports next to the P&L: every category as a tree, where the
 * money came from and went, and who owes what.
 */
class OverviewController extends Controller
{
    public function categories(Request $request, CategoryTree $tree): Response|StreamedResponse
    {
        $scope = ReportScope::from($request);
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $data = $tree->build($scope, $from, $to);

        if ($request->query('format') === 'csv') {
            $keys = array_column($data['columns'], 'key');

            return CsvDownload::stream($this->filename('categories', $scope, $from, $to), [
                [__('Code'), __('Category'), __('Level'), __('Entries'), ...$keys, __('Total').' '.$data['currency']],
                ...array_map(fn ($r) => [$r['code'], str_repeat('  ', $r['depth']).$r['name'], $r['depth'], $r['entries'],
                    ...array_map(fn ($k) => $r['columns'][$k], $keys), $r['total']], $data['rows']),
            ]);
        }

        return Inertia::render('finance/reports/categories', [
            ...$this->props($request, $scope),
            'report' => $data,
            'filters' => ['entity' => $scope->entityId ?? 'all', 'from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    public function funding(Request $request, Funding $funding, LedgerTotals $totals): Response|StreamedResponse
    {
        $scope = ReportScope::from($request);
        // Since the very beginning unless asked otherwise.
        [$from, $to] = $this->period($request, $totals->firstDate($scope->ids()) ?? CarbonImmutable::today()->startOfYear());
        $data = $funding->build($scope, $from, $to);

        if ($request->query('format') === 'csv') {
            $rows = [[__('Section'), __('Item'), __('Amount').' '.$data['currency']]];
            foreach ($this->fundingLabels() as $group => $label) {
                $rows[] = [$label, '', $data['groups'][$group]['total']];
                foreach ($data['groups'][$group]['items'] as $i) {
                    $rows[] = [$label, trim($i['code'].' '.$i['name']), $i['amount']];
                }
            }
            $rows[] = [];
            $rows[] = [__('Money in (funding)'), '', $data['funding']];
            $rows[] = [__('Income'), '', $data['income']];
            $rows[] = [__('Spent'), '', $data['spent']];
            $rows[] = [__('Cash at the start'), '', $data['cash']['start']];
            $rows[] = [__('Cash now'), '', $data['cash']['end']];
            $rows[] = [__('Monthly burn'), '', $data['burn']];
            $rows[] = [__('Runway (months)'), '', $data['runway']];
            $rows[] = [];
            $rows[] = [__('Month'), __('Funding'), __('Income'), __('Spent'), __('Net')];
            foreach ($data['monthly'] as $m) {
                $rows[] = [$m['month'], $m['funding'], $m['revenue'], $m['costs'], $m['net']];
            }

            return CsvDownload::stream($this->filename('funding', $scope, $from, $to), $rows);
        }

        return Inertia::render('finance/reports/funding', [
            ...$this->props($request, $scope),
            'report' => $data,
            'filters' => ['entity' => $scope->entityId ?? 'all', 'from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    public function debts(Request $request, Debts $debts): Response|StreamedResponse
    {
        $scope = ReportScope::from($request);
        $asOf = $this->day($request->query('as_of')) ?? CarbonImmutable::today();
        $data = $debts->build($scope, $asOf);

        if ($request->query('format') === 'csv') {
            $labels = ['owe' => __('We owe'), 'owed' => __('Owed to us'), 'intercompany' => __('Between our companies')];
            $rows = [[__('Section'), __('Group'), __('Who'), __('Account'), __('Entity'), __('Currency'), __('Amount held'), __('Value').' '.$data['currency']]];
            foreach ($labels as $side => $label) {
                foreach ($data['sections'][$side] as $g) {
                    foreach ($g['items'] as $i) {
                        $rows[] = [$label, $g['name'], $i['who'], $i['account'], $i['entity'], $i['currency'], $i['native'], $i['value']];
                    }
                }
            }
            $rows[] = [];
            $rows[] = [__('We owe'), '', '', '', '', '', '', $data['owe']];
            $rows[] = [__('Owed to us'), '', '', '', '', '', '', $data['owed']];

            return CsvDownload::stream("debts-{$this->scopeCode($scope)}-{$asOf->toDateString()}.csv", $rows);
        }

        return Inertia::render('finance/reports/debts', [
            ...$this->props($request, $scope),
            'report' => $data,
            'filters' => ['entity' => $scope->entityId ?? 'all', 'asOf' => $asOf->toDateString()],
        ]);
    }

    public function forecast(Request $request, Forecast $forecast): Response|StreamedResponse
    {
        $scope = ReportScope::from($request);
        /** @var User $user */
        $user = $request->user();
        $months = (int) $request->query('months', '12');
        $months = in_array($months, [3, 6, 12, 24], true) ? $months : 12;
        $data = $forecast->build($scope, $user, $months);

        if ($request->query('format') === 'csv') {
            $labels = $this->forecastLabels();
            $rows = [[__('Section'), __('Item'), __('Details'), __('Entity'), __('Amount'), __('Currency'), ...$data['months'], __('Total').' '.$data['currency']]];
            foreach ($data['sections'] as $section) {
                foreach ($section['items'] as $i) {
                    $rows[] = [$labels[$section['key']], $i['label'], $i['detail'], $i['entity'], $i['amount'], $i['currency'], ...array_values($i['columns']), $i['total']];
                }
                $rows[] = [$labels[$section['key']], __('Total'), '', '', '', '', ...array_values($section['columns']), $section['total']];
            }
            $rows[] = [];
            $rows[] = [__('Net'), '', '', '', '', '', ...array_values($data['net']), $data['totals']['net']];
            $rows[] = [__('Cash at the end of the month'), '', '', '', '', '', ...array_values($data['cash'])];

            return CsvDownload::stream("forecast-{$this->scopeCode($scope)}-{$data['asOf']}.csv", $rows);
        }

        return Inertia::render('finance/forecast', [
            ...$this->props($request, $scope),
            'report' => $data,
            'filters' => ['entity' => $scope->entityId ?? 'all', 'months' => $months],
        ]);
    }

    /** @return array<string, string> */
    private function forecastLabels(): array
    {
        return ['income' => __('Recurring income'), 'payroll' => __('Payroll'), 'recurring' => __('Recurring payments')];
    }

    /** @return array<string, string> */
    private function fundingLabels(): array
    {
        return [
            'owners' => __("Owners' money"),
            'loans' => __('Loans'),
            'people' => __('Paid by people from their own money'),
            'opening' => __('Opening balances'),
            'revenue' => __('Income'),
            'costs' => __('Costs'),
            'fx' => __('Exchange differences and revaluation'),
        ];
    }

    /** @return array<string, mixed> */
    private function props(Request $request, ReportScope $scope): array
    {
        /** @var User $user */
        $user = $request->user();

        return [
            'entities' => Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code', 'name']),
            'canConsolidate' => $user->can(Permission::ReportsConsolidated->value),
            'currency' => $scope->currency,
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function period(Request $request, CarbonImmutable $defaultFrom): array
    {
        $to = $this->day($request->query('to')) ?? CarbonImmutable::today();
        $from = $this->day($request->query('from')) ?? $defaultFrom;
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to];
    }

    private function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)?->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function scopeCode(ReportScope $scope): string
    {
        return $scope->consolidated ? 'holding' : (string) $scope->entities->first()?->code;
    }

    private function filename(string $report, ReportScope $scope, CarbonImmutable $from, CarbonImmutable $to): string
    {
        return "{$report}-{$this->scopeCode($scope)}-{$from->toDateString()}-{$to->toDateString()}.csv";
    }
}
