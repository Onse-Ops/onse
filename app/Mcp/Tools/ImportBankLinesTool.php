<?php

namespace App\Mcp\Tools;

use App\Banking\BankInbox;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Mcp\Support\Resolve;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('import-bank-lines')]
#[Description('Put bank statement lines (read from a PDF, XLSX or CSV statement) into the bank inbox of one account, where they are booked or matched. Lines already imported (same date, amount and reference) are marked as possible duplicates. Amount: negative = money out.')]
class ImportBankLinesTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $entity = Resolve::entity($user, $request->get('entity'), Permission::FinancePost);
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $entity);
        $account = Resolve::moneyAccount($entity, $request->get('account', ''));
        $data = Validator::make($request->all(), [
            'source' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:5000'],
            'lines.*.date' => ['required', 'date_format:Y-m-d'],
            'lines.*.amount' => ['required', 'string', 'max:64'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.reference' => ['nullable', 'string', 'max:255'],
            'lines.*.counterparty' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $support = app(OperationSupport::class);
        $lines = [];
        foreach (array_values($data['lines']) as $i => $l) {
            $amount = $support->amount((string) $l['amount'], "lines.{$i}.amount", $account->currency_code);
            if ($amount->isZero()) {
                continue;
            }
            $lines[] = ['date' => $l['date'], 'amount' => Money::str($amount), 'description' => $l['description'] ?? null, 'reference' => $l['reference'] ?? null, 'counterparty' => $l['counterparty'] ?? null];
        }
        if ($lines === []) {
            throw new LedgerException(__('No statement lines with an amount.'), 'lines');
        }

        $dryRun = (bool) $request->get('dry_run', false);
        if ($dryRun) {
            DB::beginTransaction();
        }
        try {
            $import = app(BankInbox::class)->importLines($account, $lines, (string) ($data['source'] ?? 'Assistant import'), ['source' => 'mcp'], $user);
            $result = ['dry_run' => $dryRun, 'import_id' => $dryRun ? null : $import->id, 'lines' => $import->rows_count, 'possible_duplicates' => $import->duplicates_count, 'inbox_url' => route('finance.bank-inbox.index')];
        } finally {
            if ($dryRun) {
                DB::rollBack();
            }
        }

        return $this->json($result);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'account' => $schema->string()->description('Money account name, IBAN/identifier or id')->required(),
            'source' => $schema->string()->description('File name of the statement'),
            'lines' => $schema->array()->items($schema->object([
                'date' => $schema->string()->required(),
                'amount' => $schema->string()->description('Signed, account currency, dot decimals')->required(),
                'description' => $schema->string(),
                'reference' => $schema->string(),
                'counterparty' => $schema->string(),
            ]))->required(),
            'dry_run' => $schema->boolean(),
        ];
    }
}
