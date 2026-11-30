<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\Reports\Balances;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('balances')]
#[Description('Balances of money accounts and crypto wallets (native, functional and reporting currency). Optionally for one entity (id or code).')]
class BalancesTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $ids = $request->get('entity') !== null
            ? [$this->entity($user, $request->get('entity'), Permission::FinanceView)->id]
            : Entity::query()->accessibleBy($user, Permission::FinanceView)->pluck('id')->all();
        $accounts = MoneyAccount::query()->active()->with('entity:id,code,functional_currency')->whereIn('entity_id', $ids)->orderBy('entity_id')->orderBy('name')->get();
        $currency = Settings::reportingCurrency();
        $balances = app(Balances::class)->forAccounts($accounts, CarbonImmutable::today(), $currency);

        return $this->json([
            'reporting_currency' => $currency,
            'accounts' => $accounts->map(fn (MoneyAccount $m) => [
                'id' => $m->id, 'entity' => $m->entity->code, 'name' => $m->name, 'type' => $m->type->value, 'currency' => $m->currency_code,
                'balance' => $balances[$m->id]['native'] ?? '0',
                'functional' => $balances[$m->id]['functional'] ?? '0',
                'reporting' => $balances[$m->id]['reporting'] ?? null,
            ])->values(),
        ]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['entity' => $schema->string()->description('Entity id or code; all visible entities when omitted.')];
    }
}
