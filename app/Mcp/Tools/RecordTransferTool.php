<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\Operations\RecordTransfer;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('record-transfer')]
#[Description('Move money between two accounts of the same entity (different currencies: give both amounts). Creates a draft unless post is true.')]
class RecordTransferTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'entity' => ['required'],
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required', 'integer'],
            'amount_from' => ['required', 'string', 'max:40'],
            'amount_to' => ['nullable', 'string', 'max:40'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'post' => ['nullable', 'boolean'],
        ]);
        $entity = $this->entity($user, $data['entity'], Permission::FinancePost);

        $entry = app(RecordTransfer::class)->handle([
            'entity_id' => $entity->id,
            'date' => $data['date'] ?? now()->toDateString(),
            'from_account_id' => $data['from_account_id'],
            'to_account_id' => $data['to_account_id'],
            'amount_from' => $data['amount_from'],
            'amount_to' => $data['amount_to'] ?? null,
            'description' => $data['description'],
        ], $user, (bool) ($data['post'] ?? false));

        return $this->json(['id' => $entry->id, 'status' => $entry->status->value, 'number' => $entry->number, 'url' => route('finance.transactions.show', $entry)]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'from_account_id' => $schema->integer()->required(),
            'to_account_id' => $schema->integer()->required(),
            'amount_from' => $schema->string()->required(),
            'amount_to' => $schema->string()->description('Only when the currencies differ.'),
            'date' => $schema->string()->description('YYYY-MM-DD, default today.'),
            'description' => $schema->string()->required(),
            'post' => $schema->boolean()->description('Post at once (default false: a draft).'),
        ];
    }
}
