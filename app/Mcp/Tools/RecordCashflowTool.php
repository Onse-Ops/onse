<?php

namespace App\Mcp\Tools;

use App\Enums\AccountType;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\Imports\DuplicateGuard;
use App\Ledger\Operations\RecordCashflow;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Shared by record-expense / record-income. Creates a draft unless
 * `post: true` (PRD §11); the approval limit still applies.
 */
abstract class RecordCashflowTool extends OnseTool
{
    abstract protected function type(): JournalType;

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'entity' => ['required'],
            'money_account_id' => ['required', 'integer'],
            'category' => ['required', 'string'],
            'amount' => ['required', 'string', 'max:40'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'rate' => ['nullable', 'string', 'max:40'],
            'post' => ['nullable', 'boolean'],
            'allow_duplicate' => ['nullable', 'boolean'],
        ]);
        $entity = $this->entity($user, $data['entity'], Permission::FinancePost);
        $category = $this->category($entity, (string) $data['category']);
        $account = MoneyAccount::query()->whereKey((int) $data['money_account_id'])->where('entity_id', $entity->id)->first();
        if ($account !== null && ! ($data['allow_duplicate'] ?? false)) {
            DuplicateGuard::check($account, $data['date'] ?? now()->toDateString(), $data['amount'], moneyOut: $this->type() === JournalType::Expense);
        }

        $entry = app(RecordCashflow::class)->handle($this->type(), [
            'entity_id' => $entity->id,
            'date' => $data['date'] ?? now()->toDateString(),
            'money_account_id' => $data['money_account_id'],
            'category_id' => $category === null ? 0 : $category->id,
            'amount' => $data['amount'],
            'rate' => $data['rate'] ?? null,
            'counterparty_id' => $data['counterparty_id'] ?? null,
            'description' => $data['description'],
        ], $user, (bool) ($data['post'] ?? false));

        return $this->json([
            'id' => $entry->id,
            'status' => $entry->status->value,
            'number' => $entry->number,
            'url' => route('finance.transactions.show', $entry),
            'note' => ! $entry->isPosted() && ($data['post'] ?? false) ? 'Above the approval limit: saved as a draft for a second approver.' : null,
        ]);
    }

    private function category(Entity $entity, string $ref): ?GlAccount
    {
        $type = $this->type() === JournalType::Expense ? AccountType::Expense : AccountType::Revenue;

        $query = fn () => GlAccount::query()->categories($type)->where('entity_id', $entity->id);

        // An account code first ("6400"), else an id.
        return $query()->where('code', $ref)->first() ?? (ctype_digit($ref) ? $query()->whereKey((int) $ref)->first() : null);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Entity id or code.')->required(),
            'money_account_id' => $schema->integer()->description('Money account id (see the balances tool).')->required(),
            'category' => $schema->string()->description('Category account code (e.g. "6400") or id.')->required(),
            'amount' => $schema->string()->description('Positive amount in the account currency, e.g. "120.50".')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, default today.'),
            'description' => $schema->string()->required(),
            'counterparty_id' => $schema->integer(),
            'rate' => $schema->string()->description('Optional exchange rate to the entity currency.'),
            'post' => $schema->boolean()->description('Post at once (default false: a draft).'),
            'allow_duplicate' => $schema->boolean()->description('Book it even if the same payment (day, account, amount) is already booked.'),
        ];
    }
}
