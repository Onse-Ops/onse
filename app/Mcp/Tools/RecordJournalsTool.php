<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\Operations\RecordManualJournal;
use App\Mcp\Support\Resolve;
use App\Models\User;
use App\Modules\Module;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('record-journals')]
#[Description('Manual journal entries (e.g. from an accountant\'s adjustments or a trial balance import): balanced debit/credit lines on chart codes. Needs finance.journal_manual. Drafts unless post is true.')]
class RecordJournalsTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Accounting];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::FinanceJournalManual);
        Gate::forUser($user)->authorize(Permission::FinanceJournalManual->value, $entity);
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $entity);
        $this->validate($item, [
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.side' => ['required', 'in:debit,credit'],
            'lines.*.account' => ['required', 'string', 'max:64'],
            'lines.*.amount' => ['required', 'string', 'max:64'],
            'lines.*.currency' => ['nullable', 'string', Rule::exists('currencies', 'code')],
            'lines.*.rate' => ['nullable', 'string', 'max:64'],
            'lines.*.counterparty' => ['nullable', 'string', 'max:255'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
        ]);
        $create = (bool) $request->get('create_missing_counterparties', false);
        $lines = array_map(fn (array $l) => [
            'account_id' => Resolve::glAccount($entity, $l['account'] ?? '')->id,
            'side' => $l['side'],
            'amount' => (string) $l['amount'],
            'currency' => isset($l['currency']) ? mb_strtoupper((string) $l['currency']) : null,
            'rate' => $l['rate'] ?? null,
            'counterparty_id' => Resolve::counterparty($user, $l['counterparty'] ?? null, $create)?->id,
            'description' => $l['description'] ?? null,
        ], array_values($item['lines']));

        $entry = app(RecordManualJournal::class)->handle(['entity_id' => $entity->id, 'date' => $item['date'], 'description' => $item['description'], 'lines' => $lines], $user, (bool) $request->get('post', false));

        return ['id' => $entry->id, 'status' => $entry->status->value, 'number' => $entry->number];
    }

    protected function extraSchema(JsonSchema $schema): array
    {
        return [
            'post' => $schema->boolean()->description('Post the entries (default false: drafts).'),
            'create_missing_counterparties' => $schema->boolean(),
        ];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'date' => $schema->string()->required(),
            'description' => $schema->string()->required(),
            'lines' => $schema->array()->items($schema->object([
                'account' => $schema->string()->description('Chart code')->required(),
                'side' => $schema->string()->enum(['debit', 'credit'])->required(),
                'amount' => $schema->string()->required(),
                'currency' => $schema->string()->description('Default: the account or entity currency'),
                'rate' => $schema->string(),
                'counterparty' => $schema->string(),
                'description' => $schema->string(),
            ]))->required(),
        ];
    }
}
