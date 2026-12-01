<?php

namespace App\Mcp\Tools;

use App\Ledger\Imports\RecordByReference;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('record-transactions')]
#[Description('Book many expenses, incomes and transfers at once — e.g. from an expense report, invoice list or spreadsheet. Accounts by name/id, categories by chart code (list-chart), counterparties by name. Drafts unless post is true; the approval limit still applies. A payment already booked (same day, account and amount) is reported as a duplicate instead of booked twice, so a spreadsheet can safely be sent again.')]
class RecordTransactionsTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        $entry = app(RecordByReference::class)->handle($item, $user, (bool) $request->get('post', false), (bool) $request->get('create_missing_counterparties', false),
            guardDuplicates: ! ($item['allow_duplicate'] ?? false) && ! $request->get('allow_duplicates', false));

        return ['id' => $entry->id, 'status' => $entry->status->value, 'number' => $entry->number, 'url' => route('finance.transactions.show', $entry)];
    }

    protected function extraSchema(JsonSchema $schema): array
    {
        return [
            'post' => $schema->boolean()->description('Post the entries (default false: drafts for review).'),
            'create_missing_counterparties' => $schema->boolean()->description('Add counterparties that do not exist yet as vendors.'),
            'allow_duplicates' => $schema->boolean()->description('Book items even when the same payment (day, account, amount) is already booked. Default false: such items are reported, not booked.'),
        ];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['expense', 'income', 'transfer'])->required(),
            'entity' => $schema->string()->required(),
            'date' => $schema->string()->description('YYYY-MM-DD')->required(),
            'description' => $schema->string()->required(),
            'amount' => $schema->string()->description('Positive, in the (from) account currency, dot decimals: "1250.50"')->required(),
            'account' => $schema->string()->description('expense/income: money account name or id'),
            'category' => $schema->string()->description('expense/income: chart code, e.g. 6400'),
            'counterparty' => $schema->string()->description('expense/income: name or id'),
            'from_account' => $schema->string()->description('transfer'),
            'to_account' => $schema->string()->description('transfer'),
            'amount_to' => $schema->string()->description('transfer between currencies: amount received'),
            'rate' => $schema->string()->description('Optional rate to the entity currency'),
            'rate_to' => $schema->string(),
            'allow_duplicate' => $schema->boolean()->description('This item is a separate payment even if one with the same day, account and amount exists'),
        ];
    }
}
