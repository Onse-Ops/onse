<?php

namespace App\Mcp\Tools;

use App\Enums\MoneyAccountType;
use App\Enums\Permission;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Operations\OperationSupport;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Mcp\Support\Resolve;
use App\Models\MoneyAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create-money-accounts')]
#[Description('Add bank, cash, card or payment-provider accounts (e.g. from a list of bank accounts), optionally with the opening balance on a date. Crypto wallets are added in the app (they sync from the chain).')]
class CreateMoneyAccountsTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::FinancePost);
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $entity);
        $data = $this->validate([...$item, 'currency_code' => mb_strtoupper((string) ($item['currency'] ?? '')), 'type' => $item['type'] ?? 'bank'], [
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['bank', 'cash', 'card', 'payment_provider'])],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'institution' => ['nullable', 'string', 'max:120'],
            'identifier' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'opening_balance' => ['nullable', 'string', 'max:64'],
            'opening_date' => ['nullable', 'required_with:opening_balance', 'date_format:Y-m-d'],
        ]);
        $type = MoneyAccountType::from($data['type']);

        $gl = ChartOfAccounts::createChild(ChartOfAccounts::system($entity, $type->parentSystemKey()), $data['name'].' ('.$data['currency_code'].')', ['currency_code' => $data['currency_code']]);
        $account = MoneyAccount::query()->create([
            'entity_id' => $entity->id, 'gl_account_id' => $gl->id, 'name' => $data['name'], 'type' => $type, 'currency_code' => $data['currency_code'],
            'institution' => $data['institution'] ?? null, 'identifier' => $data['identifier'] ?? null, 'notes' => $data['notes'] ?? null,
        ]);

        $openingId = null;
        if (filled($data['opening_balance'] ?? null)) {
            $amount = app(OperationSupport::class)->amount($data['opening_balance'], 'opening_balance', $data['currency_code']);
            if (! $amount->isZero()) {
                $openingId = app(RecordOpeningBalance::class)->handle($account->load('entity', 'glAccount'), $amount, CarbonImmutable::parse($data['opening_date'])->startOfDay(), null, $user)->id;
            }
        }

        return ['id' => $account->id, 'opening_entry_id' => $openingId];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'name' => $schema->string()->description('e.g. Revolut EUR')->required(),
            'type' => $schema->string()->enum(['bank', 'cash', 'card', 'payment_provider']),
            'currency' => $schema->string()->required(),
            'institution' => $schema->string()->description('Bank or provider'),
            'identifier' => $schema->string()->description('IBAN, masked card number…'),
            'notes' => $schema->string(),
            'opening_balance' => $schema->string()->description('Balance on opening_date (negative for overdraft)'),
            'opening_date' => $schema->string()->description('YYYY-MM-DD'),
        ];
    }
}
