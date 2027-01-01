<?php

namespace App\Mcp\Tools;

use App\Banking\BankInbox;
use App\Enums\AccountType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\BankImportRow;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('book-bank-lines')]
#[Description('Work through the bank inbox (see bank-inbox). book: record the line as an expense (money out) or income (money in) with a category, as a refund of an earlier cost (money in with refund: true and the expense category), or as a transfer to/from another account of the same entity (kind: transfer); drafts unless post is true, and the approval limit still applies. link: match the line to a posted entry already in the books (same account, amount and direction, within a few days). ignore: not to be booked. reopen: back to the inbox (a draft it created is deleted; a posted one must be reversed first with manage-transactions). A possible duplicate is booked only with confirm_duplicate.')]
class BookBankLinesTool extends BatchTool
{
    public const ACTIONS = ['book', 'link', 'ignore', 'reopen'];

    protected function item(array $item, User $user, Request $request): array
    {
        $data = $this->validate($item, [
            'row' => ['required', 'integer'],
            'action' => ['required', 'in:'.implode(',', self::ACTIONS)],
            'kind' => ['nullable', 'in:cashflow,transfer'],
            'category' => ['nullable', 'string', 'max:255'],
            'counterparty' => ['nullable', 'string', 'max:255'],
            'other_account' => ['nullable', 'string', 'max:255'],
            'amount_other' => ['nullable', 'string', 'max:60'],
            'rate_other' => ['nullable', 'string', 'max:40'],
            'rate' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:255'],
            'entry' => ['nullable', 'integer'],
            'confirm_duplicate' => ['nullable', 'boolean'],
            'refund' => ['nullable', 'boolean'],
            'splits' => ['nullable', 'array', 'min:2', 'max:20'],
            'splits.*.category' => ['required', 'string', 'max:255'],
            'splits.*.amount' => ['required', 'string', 'max:60'],
            'splits.*.refund' => ['nullable', 'boolean'],
        ]);
        // Unknown rows and rows of other entities get the same answer.
        $row = BankImportRow::query()->with('moneyAccount.entity')->whereKey((int) $data['row'])->first();
        if ($row === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $row->moneyAccount->entity_id);
        $inbox = app(BankInbox::class);

        switch ($data['action']) {
            case 'book':
                $entity = $row->moneyAccount->entity;
                $transfer = ($data['kind'] ?? 'cashflow') === 'transfer';
                $input = [
                    'kind' => $transfer ? 'transfer' : 'cashflow',
                    'description' => $data['description'] ?? null,
                    'rate' => $data['rate'] ?? null,
                    'confirm_duplicate' => (bool) ($data['confirm_duplicate'] ?? false),
                ];
                if ($transfer) {
                    $input += [
                        'other_account_id' => Resolve::moneyAccount($entity, $data['other_account'] ?? '', 'other_account')->id,
                        'amount_other' => $data['amount_other'] ?? null,
                        'rate_other' => $data['rate_other'] ?? null,
                    ];
                } else {
                    $out = BigDecimal::of($row->amount)->isNegative();
                    // Said, not guessed: a cost category for money in is usually a mistake.
                    $refund = (bool) ($data['refund'] ?? false);
                    $splits = array_values($data['splits'] ?? []);
                    if ($out && ($refund || collect($splits)->contains(fn (array $s) => (bool) ($s['refund'] ?? false)))) {
                        throw new LedgerException(__('A refund is money in: this line is money out.'), 'refund');
                    }
                    $type = fn (bool $refund) => $out || $refund ? AccountType::Expense : AccountType::Revenue;
                    $input += [
                        'category_id' => $splits === [] ? Resolve::category($entity, $data['category'] ?? '', $type($refund))->id : null,
                        'splits' => array_map(fn (array $s) => ['category_id' => Resolve::category($entity, $s['category'], $type((bool) ($s['refund'] ?? $refund)))->id, 'amount' => (string) $s['amount']], $splits),
                        'counterparty_id' => Resolve::counterparty($user, $data['counterparty'] ?? null, (bool) $request->get('create_missing_counterparties', false))?->id,
                    ];
                }
                $entry = $inbox->book($row, $input, $user, (bool) $request->get('post', false));

                return ['row' => $row->id, 'status' => 'booked', 'entry' => ['id' => $entry->id, 'status' => $entry->status->value, 'number' => $entry->number]];
            case 'link':
                $inbox->link($row, (int) $this->validate($data, ['entry' => ['required', 'integer']])['entry'], $user);
                break;
            case 'ignore':
                $inbox->ignore($row, $user);
                break;
            default:
                $inbox->reopen($row, $user);
        }
        $row->refresh();

        return ['row' => $row->id, 'status' => $row->status, 'entry_id' => $row->journal_entry_id];
    }

    protected function extraSchema(JsonSchema $schema): array
    {
        return [
            'post' => $schema->boolean()->description('Post booked entries (default false: drafts for review).'),
            'create_missing_counterparties' => $schema->boolean()->description('Add counterparties that do not exist yet as vendors.'),
        ];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'row' => $schema->integer()->description('Inbox line id (bank-inbox).')->required(),
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'kind' => $schema->string()->enum(['cashflow', 'transfer'])->description('book: cashflow (default; expense or income by the sign) or transfer.'),
            'category' => $schema->string()->description('book cashflow: chart code (e.g. 6400), name or id; an expense category for money out, income for money in.'),
            'splits' => $schema->array()->items($schema->object([
                'category' => $schema->string()->required(),
                'amount' => $schema->string()->description('Positive, account currency')->required(),
                'refund' => $schema->boolean()->description('This part returns an earlier cost (default: refund of the line).'),
            ]))->description('book cashflow: several categories instead of category; the amounts add up to the line exactly.'),
            'refund' => $schema->boolean()->description('book cashflow: money in that returns an earlier cost; category is then the expense category, which it lowers.'),
            'counterparty' => $schema->string()->description('book cashflow: name or id.'),
            'other_account' => $schema->string()->description('book transfer: the other money account of the entity (name, IBAN or id).'),
            'amount_other' => $schema->string()->description('book transfer between currencies: amount on the other account.'),
            'rate_other' => $schema->string()->description('book transfer: rate of the other account to the entity currency.'),
            'rate' => $schema->string()->description('Optional rate of this account to the entity currency.'),
            'description' => $schema->string()->description('book: default the statement text.'),
            'entry' => $schema->integer()->description('link: id of the posted entry (list-transactions).'),
            'confirm_duplicate' => $schema->boolean()->description('book: the line looks like an earlier import; book it anyway.'),
        ];
    }
}
