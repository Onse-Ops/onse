<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Mcp\Support\Resolve;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-accounts')]
#[IsReadOnly]
#[Description('Money accounts (bank, cash, card, crypto wallet, personal) with id, name, currency and identifier (IBAN/card/address) — to match a statement to its account.')]
class ListAccountsTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $ids = $request->get('entity') !== null
            ? [Resolve::entity($user, $request->get('entity'), Permission::FinanceView)->id]
            : Entity::query()->accessibleBy($user, Permission::FinanceView)->pluck('id')->all();

        return $this->json(MoneyAccount::query()->active()->with('entity:id,code')->whereIn('entity_id', $ids)->orderBy('entity_id')->orderBy('name')->get()->map(fn (MoneyAccount $m) => [
            'id' => $m->id, 'entity' => $m->entity->code, 'name' => $m->name, 'type' => $m->type->value, 'currency' => $m->currency_code,
            'institution' => $m->institution, 'identifier' => $m->identifier,
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['entity' => $schema->string()->description('Entity code or id; all visible entities when omitted.')];
    }
}
