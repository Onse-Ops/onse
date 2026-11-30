<?php

namespace App\Http\Controllers\Api\V1;

use App\Banking\BankInbox;
use App\Enums\Permission;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Mcp\Support\Resolve;
use App\Models\ApiReceipt;
use App\Models\MoneyAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Bank and payment lines into the bank inbox, where a person books or
 * matches them. A line whose external_id this integration already sent is
 * skipped; lines without one go through the inbox's own duplicate check.
 */
class BankLineController extends ApiController
{
    private const MAX_LINES = 1000;

    public function store(Request $request): JsonResponse
    {
        $integration = $this->integration($request);
        $user = $this->actor($request);
        $entity = Resolve::entity($user, $request->input('entity'), Permission::FinancePost);
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $entity);
        $account = Resolve::moneyAccount($entity, $request->input('account'));
        $data = $request->validate([
            'source' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*' => ['array'],
            'lines.*.external_id' => ['nullable', 'string', 'max:191'],
            'lines.*.date' => ['required', 'date_format:Y-m-d'],
            'lines.*.amount' => ['required', 'string', 'max:64'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.reference' => ['nullable', 'string', 'max:255'],
            'lines.*.counterparty' => ['nullable', 'string', 'max:255'],
        ]);
        $support = app(OperationSupport::class);
        $parsed = [];
        foreach ($data['lines'] as $i => $l) {
            $amount = $support->amount((string) $l['amount'], "lines.{$i}.amount", $account->currency_code);
            $parsed[$i] = [
                'external_id' => isset($l['external_id']) && trim($l['external_id']) !== '' ? trim($l['external_id']) : null,
                'date' => $l['date'], 'amount' => Money::str($amount),
                'description' => $l['description'] ?? null, 'reference' => $l['reference'] ?? null, 'counterparty' => $l['counterparty'] ?? null,
                'zero' => $amount->isZero(),
            ];
        }

        $result = DB::transaction(function () use ($integration, $user, $account, $parsed, $data) {
            // Serialise sends for one account so the external_id check is reliable.
            MoneyAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            // Bank and provider ids are often unique only per account.
            $kind = 'bank_line:'.$account->id;
            $ids = array_values(array_filter(array_column($parsed, 'external_id')));
            $known = $ids === [] ? collect() : ApiReceipt::query()->where('integration_id', $integration->id)->where('kind', $kind)
                ->whereIn('external_id', $ids)->pluck('subject_id', 'external_id');

            $status = [];
            $new = [];
            $seen = [];
            foreach ($parsed as $i => $l) {
                $ext = $l['external_id'];
                if ($ext !== null && ($known->has($ext) || isset($seen[$ext]))) {
                    $status[$i] = ['status' => 'duplicate', 'row_id' => $known[$ext] ?? null];
                } elseif ($l['zero']) {
                    $status[$i] = ['status' => 'skipped', 'row_id' => null];
                } else {
                    $new[$i] = $l;
                    $status[$i] = ['status' => 'created', 'row_id' => null];
                }
                if ($ext !== null) {
                    $seen[$ext] = true;
                }
            }

            $import = null;
            if ($new !== []) {
                $lines = array_values(array_map(fn (array $l) => array_intersect_key($l, array_flip(['date', 'amount', 'description', 'reference', 'counterparty'])), $new));
                $import = app(BankInbox::class)->importLines($account, $lines, (string) ($data['source'] ?? $integration->name), ['source' => 'api', 'integration_id' => $integration->id], $user);
                $rows = $import->rows()->orderBy('id')->get(['id', 'status']);
                foreach (array_keys($new) as $n => $i) {
                    $row = $rows[$n];
                    $status[$i] = ['status' => 'created', 'row_id' => $row->id, 'possible_duplicate' => $row->status === 'duplicate'];
                    if ($new[$i]['external_id'] !== null) {
                        ApiReceipt::query()->create(['integration_id' => $integration->id, 'kind' => $kind, 'external_id' => $new[$i]['external_id'], 'subject_type' => 'bank_import_row', 'subject_id' => $row->id]);
                    }
                }
            }

            return ['import' => $import, 'status' => $status];
        });

        $status = $result['status'];
        $lines = [];
        foreach ($parsed as $i => $l) {
            $lines[] = ['index' => $i, 'external_id' => $l['external_id'], ...$status[$i]];
        }
        $count = fn (string $s) => count(array_filter($status, fn (array $x) => $x['status'] === $s));

        return response()->json([
            'import_id' => $result['import']?->id,
            'created' => $count('created'),
            'duplicates' => $count('duplicate'),
            'skipped' => $count('skipped'),
            'possible_duplicates' => $result['import'] !== null ? $result['import']->duplicates_count : 0,
            'lines' => $lines,
        ], $result['import'] !== null ? 201 : 200);
    }
}
