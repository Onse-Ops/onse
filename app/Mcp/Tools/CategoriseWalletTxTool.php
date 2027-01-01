<?php

namespace App\Mcp\Tools;

use App\Crypto\CategoriseTransaction;
use App\Enums\Permission;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Modules\Module;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('categorise-wallet-tx')]
#[Description('Book a wallet inbox transfer: expense, income, fee, transfer (own account), intercompany, link (to an entry) or ignore. Creates a draft unless post is true.')]
class CategoriseWalletTxTool extends OnseTool
{
    public function modules(): array
    {
        return [Module::Crypto];
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'transaction_id' => ['required', 'integer'],
            'action' => ['required', 'in:'.implode(',', CategoriseTransaction::ACTIONS)],
            'category_id' => ['nullable', 'integer'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'money_account_id' => ['nullable', 'integer'],
            'journal_entry_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:500'],
            'post' => ['nullable', 'boolean'],
        ]);
        $tx = WalletTransaction::query()->whereKey($data['transaction_id'])->first();
        $entityId = $tx?->wallet()->value('entity_id');
        if ($tx === null || ! $user->can(Permission::WalletsManage->value, $entityId) || ! $user->can(Permission::FinancePost->value, $entityId)) {
            throw new AuthorizationException;
        }
        if ($data['action'] === 'intercompany') {
            $target = MoneyAccount::query()->whereKey((int) ($data['money_account_id'] ?? 0))->first();
            if ($target === null || ! $user->can(Permission::FinancePost->value, $target->entity_id)) {
                throw new AuthorizationException;
            }
        }

        $entry = app(CategoriseTransaction::class)->handle($tx, $data['action'], $data, $user, (bool) ($data['post'] ?? false));

        return $this->json(['transaction' => $tx->id, 'status' => $tx->fresh()?->status, 'entry' => $entry ? ['id' => $entry->id, 'status' => $entry->status->value, 'number' => $entry->number] : null]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'transaction_id' => $schema->integer()->description('From the wallet-inbox tool.')->required(),
            'action' => $schema->string()->enum(CategoriseTransaction::ACTIONS)->required(),
            'category_id' => $schema->integer()->description('Expense/income category account id.'),
            'counterparty_id' => $schema->integer(),
            'money_account_id' => $schema->integer()->description('Other account for transfer / intercompany.'),
            'journal_entry_id' => $schema->integer()->description('For link.'),
            'description' => $schema->string(),
            'post' => $schema->boolean()->description('Post at once (default false: a draft).'),
        ];
    }
}
