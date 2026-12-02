<?php

namespace App\Http\Controllers\Finance;

use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Reports\AccountStatement;
use App\Ledger\Reports\TrialBalance;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\User;
use App\Support\FinanceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportController extends Controller
{
    public function trialBalance(Request $request, TrialBalance $report): Response|StreamedResponse
    {
        $entity = FinanceContext::entity($request, Permission::FinanceView);
        $asOf = $this->day($request->query('as_of')) ?? CarbonImmutable::today();
        $from = $this->day($request->query('from'));
        // A start after the as-of date is no period at all: show the cumulative balance.
        if ($from !== null && $from->gt($asOf)) {
            $from = null;
        }
        $data = $report->build($entity, $asOf, $from);

        if ($request->query('format') === 'csv') {
            return $this->csv("trial-balance-{$entity->code}-{$asOf->toDateString()}.csv", [
                [__('Code'), __('Account'), __('Type'), __('Debit turnover'), __('Credit turnover'), __('Debit balance'), __('Credit balance')],
                ...array_map(fn ($r) => [$r['code'], $r['name'], $r['type'], $r['debitTurnover'], $r['creditTurnover'], $r['balanceDebit'], $r['balanceCredit']], $data['rows']),
                ['', __('Total'), '', '', '', $data['totals']['debit'], $data['totals']['credit']],
            ]);
        }

        return Inertia::render('finance/reports/trial-balance', [
            ...$this->entityProps($request->user(), $entity),
            'report' => $data,
            'filters' => ['asOf' => $asOf->toDateString(), 'from' => $from?->toDateString()],
        ]);
    }

    public function statement(Request $request, AccountStatement $report): Response|StreamedResponse
    {
        $entity = FinanceContext::entity($request, Permission::FinanceView);
        $accounts = GlAccount::query()->where('entity_id', $entity->id)->where('is_postable', true)->orderBy('code')->get(['id', 'code', 'name', 'currency_code']);

        $account = $request->filled('account')
            ? $accounts->firstWhere('id', $request->integer('account'))
            : null;

        $to = $this->day($request->query('to')) ?? CarbonImmutable::today();
        $from = $this->day($request->query('from')) ?? $to->startOfYear();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        // Reversed entries and their reversals cancel out: hidden unless asked for.
        $corrections = $request->boolean('corrections');
        $data = $account ? $report->build($account, $from, $to, $corrections) : null;

        if ($account && $data && $request->query('format') === 'csv') {
            return $this->csv("statement-{$entity->code}-{$account->code}-{$from->toDateString()}-{$to->toDateString()}.csv", [
                [__('Date'), __('Number'), __('Type'), __('Description'), __('Counterparty'), __('Debit'), __('Credit'), __('Amount'), __('Currency'), __('Balance')],
                ['', '', '', __('Opening balance'), '', '', '', '', '', $data['opening']],
                ...array_map(fn ($l) => [$l['date'], $l['number'], JournalType::from($l['type'])->label(), $l['description'], $l['counterparty'], $l['debit'], $l['credit'], $l['amount'], $l['currency'], $l['balance']], $data['lines']),
                ['', '', '', __('Closing balance'), '', '', '', '', '', $data['closing']],
            ]);
        }

        return Inertia::render('finance/reports/statement', [
            ...$this->entityProps($request->user(), $entity),
            'accounts' => $accounts->map(fn (GlAccount $a) => ['id' => $a->id, 'label' => $a->label(), 'currency' => $a->currency_code])->values(),
            'account' => $account ? ['id' => $account->id, 'label' => $account->label(), 'currency' => $account->currency_code] : null,
            'report' => $data,
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'corrections' => $corrections],
        ]);
    }

    /** @return array<string, mixed> */
    private function entityProps(User $user, Entity $entity): array
    {
        Gate::forUser($user)->authorize(Permission::FinanceView->value, $entity);

        return [
            'entity' => ['id' => $entity->id, 'code' => $entity->code, 'name' => $entity->name, 'currency' => $entity->functional_currency],
            'entities' => FinanceContext::entities($user, Permission::FinanceView)->map->only(['id', 'code', 'name'])->values(),
        ];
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

    /** @param array<int, array<int, mixed>> $rows */
    private function csv(string $filename, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads Cyrillic correctly
            foreach ($rows as $row) {
                // Neutralise spreadsheet formula injection in text cells.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) && ! is_numeric($v) ? "'".$v : $v, $row), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
