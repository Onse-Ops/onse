<?php

namespace Tests\Feature\Finance;

use App\Enums\MoneyAccountType;
use App\Ledger\ChartOfAccounts;
use App\Models\Entity;
use App\Models\ExchangeRate;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class LedgerTestCase extends TestCase
{
    use RefreshDatabase;

    protected function entity(string $code = 'HOLD', string $currency = 'EUR'): Entity
    {
        return Entity::factory()->create(['code' => $code, 'functional_currency' => $currency]);
    }

    protected function moneyAccount(Entity $entity, string $currency = 'EUR', MoneyAccountType $type = MoneyAccountType::Bank, string $name = 'Bank'): MoneyAccount
    {
        $gl = ChartOfAccounts::createChild(ChartOfAccounts::system($entity, $type->parentSystemKey()), "$name ($currency)", ['currency_code' => $currency]);

        return MoneyAccount::query()->create([
            'entity_id' => $entity->id, 'gl_account_id' => $gl->id, 'name' => $name, 'type' => $type, 'currency_code' => $currency,
        ])->load('glAccount', 'entity');
    }

    protected function account(Entity $entity, string $code): GlAccount
    {
        return GlAccount::query()->where('entity_id', $entity->id)->where('code', $code)->firstOrFail();
    }

    /** 1 unit of $currency is worth $eur EUR on $date. */
    protected function rate(string $currency, string $eur, string $date = '2026-01-15', string $source = 'ecb'): void
    {
        ExchangeRate::query()->create(['currency_code' => $currency, 'date' => $date, 'eur_value' => $eur, 'source' => $source]);
    }
}
