<?php

namespace App\Ledger;

use App\Enums\MoneyAccountType;
use App\Ledger\Operations\OperationSupport;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Opens money accounts: the account, its place in the chart and its starting balance. */
final class MoneyAccounts
{
    public function __construct(private readonly RecordOpeningBalance $opening, private readonly OperationSupport $support) {}

    /**
     * Validated input; the caller has checked finance.post in $entity.
     *
     * @param  array<string, mixed>  $data  name, currency_code; optional institution, identifier, person_id, notes, opening_balance, opening_date, opening_rate
     * @return array{account: MoneyAccount, opening: JournalEntry|null}
     */
    public function open(Entity $entity, MoneyAccountType $type, array $data, User $user): array
    {
        return DB::transaction(function () use ($entity, $type, $data, $user) {
            $gl = ChartOfAccounts::createChild(
                ChartOfAccounts::system($entity, $type->parentSystemKey()),
                $data['name'].' ('.$data['currency_code'].')',
                ['currency_code' => $data['currency_code']],
            );
            $account = MoneyAccount::query()->create([
                'entity_id' => $entity->id,
                'gl_account_id' => $gl->id,
                'name' => $data['name'],
                'type' => $type,
                'currency_code' => $data['currency_code'],
                'institution' => $data['institution'] ?? null,
                'identifier' => $data['identifier'] ?? null,
                'person_id' => $type === MoneyAccountType::Personal ? $data['person_id'] ?? null : null,
                'notes' => $data['notes'] ?? null,
            ]);

            $entry = null;
            if (filled($data['opening_balance'] ?? null)) {
                $amount = $this->support->amount($data['opening_balance'], 'opening_balance', $data['currency_code']);
                if (! $amount->isZero()) {
                    $rate = $data['opening_rate'] ?? null;
                    $entry = $this->opening->handle($account->load('entity', 'glAccount'), $amount, CarbonImmutable::parse($data['opening_date'] ?? 'today')->startOfDay(), $rate === null ? null : (string) $rate, $user);
                }
            }

            return ['account' => $account, 'opening' => $entry];
        });
    }
}
