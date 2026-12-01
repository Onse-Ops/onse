<?php

namespace App\Ledger\Imports;

use App\Enums\AccountType;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordTransfer;
use App\Mcp\Support\Resolve;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\ItemValidator;
use Illuminate\Support\Facades\Gate;

/**
 * One expense, income or transfer given by references (entity code, account
 * name/IBAN/id, chart code, counterparty name), as documents and external
 * services describe them. Shared by the MCP tool and the REST API; the
 * approval limit still applies when posting.
 */
final class RecordByReference
{
    /**
     * @param  array<string, mixed>  $item
     * @param  bool  $guardDuplicates  refuse a payment already booked (same day, account, amount)
     */
    public function handle(array $item, User $user, bool $post, bool $createCounterparties = false, bool $guardDuplicates = false): JournalEntry
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::FinancePost);
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $entity);
        $type = (string) (is_scalar($item['type'] ?? null) ? $item['type'] : '');
        ItemValidator::validate($item, [
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:500'],
            'amount' => ['required', 'string', 'max:64'],
            'amount_to' => ['nullable', 'string', 'max:64'],
            'rate' => ['nullable', 'string', 'max:64'],
            'rate_to' => ['nullable', 'string', 'max:64'],
            'account' => ['nullable', 'string', 'max:255'],
            'from_account' => ['nullable', 'string', 'max:255'],
            'to_account' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'counterparty' => ['nullable', 'string', 'max:255'],
        ]);
        $date = (string) $item['date'];

        if ($type === 'transfer') {
            $from = Resolve::moneyAccount($entity, $item['from_account'] ?? '', 'from_account');
            $to = Resolve::moneyAccount($entity, $item['to_account'] ?? '', 'to_account');
            if ($guardDuplicates) {
                DuplicateGuard::check($from, $date, $item['amount'], moneyOut: true);
            }

            return app(RecordTransfer::class)->handle([
                'entity_id' => $entity->id, 'date' => $date, 'description' => $item['description'],
                'from_account_id' => $from->id, 'to_account_id' => $to->id,
                'amount_from' => (string) $item['amount'], 'amount_to' => $item['amount_to'] ?? null,
                'rate_from' => $item['rate'] ?? null, 'rate_to' => $item['rate_to'] ?? null,
            ], $user, $post);
        }
        if ($type === 'expense' || $type === 'income') {
            $account = Resolve::moneyAccount($entity, $item['account'] ?? '');
            $category = Resolve::category($entity, $item['category'] ?? '', $type === 'expense' ? AccountType::Expense : AccountType::Revenue);
            $counterparty = Resolve::counterparty($user, $item['counterparty'] ?? null, $createCounterparties);
            if ($guardDuplicates) {
                DuplicateGuard::check($account, $date, $item['amount'], moneyOut: $type === 'expense');
            }

            return app(RecordCashflow::class)->handle($type === 'expense' ? JournalType::Expense : JournalType::Income, [
                'entity_id' => $entity->id, 'date' => $date, 'description' => $item['description'],
                'money_account_id' => $account->id, 'category_id' => $category->id,
                'amount' => (string) $item['amount'], 'rate' => $item['rate'] ?? null,
                'counterparty_id' => $counterparty?->id,
            ], $user, $post);
        }

        throw new LedgerException(__('type must be expense, income or transfer.'), 'type');
    }
}
