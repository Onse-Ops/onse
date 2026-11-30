<?php

namespace App\Ledger\Operations;

use App\Enums\JournalType;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Starting balance of a money account, against opening balance equity.
 * $amount is what the account holds (for a personal account: what the
 * company owes the person); negative means the opposite (overdraft).
 */
final class RecordOpeningBalance
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    public function handle(MoneyAccount $account, BigDecimal $amount, CarbonImmutable $date, ?string $rate, User $user): JournalEntry
    {
        $entity = $account->entity;
        $fxRate = $this->support->rate($account->currency_code, $entity, $date, $rate, 'opening_rate');
        $equity = ChartOfAccounts::system($entity, 'opening_balance');

        // An asset account holding money is a debit; a liability (personal)
        // account owing money is a credit.
        $debitAccount = $amount->isPositive() !== $account->type->isLiability();
        $abs = $amount->abs();
        $description = __('Opening balance: :name', ['name' => $account->name], 'en');

        $lines = [
            new LineInput($account->glAccount, $debitAccount, $account->currency_code, $abs, $fxRate, null, $description),
            new LineInput($equity, ! $debitAccount, $account->currency_code, $abs, $fxRate, null, $description),
        ];

        return DB::transaction(function () use ($entity, $date, $description, $lines, $user, $account) {
            $entry = $this->ledger->createDraft($entity, $date, $description, JournalType::OpeningBalance, $lines, $user, ['money_account_id' => $account->id]);

            return $this->ledger->post($entry, $user);
        });
    }
}
