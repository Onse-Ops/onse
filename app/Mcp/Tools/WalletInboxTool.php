<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Modules\Module;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('wallet-inbox')]
#[IsReadOnly]
#[Description('On-chain wallet transfers waiting to be categorised (newest first).')]
class WalletInboxTool extends OnseTool
{
    public function modules(): array
    {
        return [Module::Crypto];
    }

    protected function run(Request $request, User $user): Response
    {
        $txs = WalletTransaction::query()->with('wallet:id,entity_id,label,chain', 'wallet.entity:id,code')
            ->where('status', WalletTransaction::PENDING)
            ->whereHas('wallet', fn ($q) => $q->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::WalletsView)->select('id')))
            ->latest('occurred_at')->limit(min(100, max(1, (int) ($request->get('limit') ?? 25))))->get();

        return $this->json($txs->map(fn (WalletTransaction $t) => [
            'id' => $t->id, 'entity' => $t->wallet->entity->code, 'wallet' => $t->wallet->label, 'chain' => $t->wallet->chain,
            'date' => $t->occurred_at->toIso8601String(), 'direction' => $t->direction,
            'amount' => (string) BigDecimal::of($t->amount)->strippedOfTrailingZeros(), 'currency' => $t->currency_code,
            'from' => $t->from_address, 'to' => $t->to_address, 'tx_hash' => $t->tx_hash,
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->description('1–100, default 25')];
    }
}
