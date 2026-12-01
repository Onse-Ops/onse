<?php

namespace App\Mcp\Tools;

use App\Ledger\Fx\ManualRates;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set-exchange-rates')]
#[Description('Save manual exchange rates (e.g. a bank\'s rate sheet), quoted as units of the currency per 1 unit of base (EUR unless given, e.g. RUB per USDT). Manual rates are never overwritten by the daily feeds. Needs finance.post for all entities.')]
class SetExchangeRatesTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        return app(ManualRates::class)->save($item, $user);
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->required(),
            'currency' => $schema->string()->required(),
            'per_eur' => $schema->string()->description('How many units of currency 1 unit of base buys, as text, e.g. "1.08" (USD per EUR) or "81.5" (RUB per USDT)')->required(),
            'base' => $schema->string()->description('Quote currency, default EUR (e.g. USDT, USD)'),
        ];
    }
}
