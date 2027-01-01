<?php

namespace App\Mcp\Tools;

use App\Banking\CategorySuggestions;
use App\Commitments\InboxPayment;
use App\Enums\Permission;
use App\Ledger\Money;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bank-inbox')]
#[IsReadOnly]
#[Description('Bank statement lines in the inbox (newest first): by default the ones waiting to be booked, including possible duplicates of an earlier import. Amount: negative = money out. suggestion = the category a bank rule gives, or else the one most earlier lines of the same payee got; check it before booking. Book, link, ignore or reopen them with book-bank-lines.')]
class BankInboxTool extends OnseTool
{
    public const STATUSES = ['waiting', 'pending', 'duplicate', 'booked', 'ignored'];

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'entity' => ['nullable'],
            'account' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $entities = isset($data['entity'])
            ? [$this->entity($user, $data['entity'], Permission::FinanceView)->id]
            : Entity::query()->accessibleBy($user, Permission::FinanceView)->pluck('id')->all();
        $status = $data['status'] ?? 'waiting';

        $rows = BankImportRow::query()->with(['moneyAccount:id,entity_id,name,currency_code', 'moneyAccount.entity:id,code', 'journalEntry:id,number,status'])
            ->whereHas('moneyAccount', fn ($q) => $q->whereIn('entity_id', $entities))
            ->when($data['account'] ?? null, fn ($q, $id) => $q->where('money_account_id', $id))
            ->when($status === 'waiting', fn ($q) => $q->whereIn('status', ['pending', 'duplicate']), fn ($q) => $q->where('status', $status))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->orderByDesc('date')->orderByDesc('id')->limit((int) ($data['limit'] ?? 50))->get();

        $suggestions = app(CategorySuggestions::class)->for($rows, InboxPayment::forLines('bank_import_row_id', $rows->pluck('id')->all()));

        return $this->json($rows->map(fn (BankImportRow $r) => [
            'id' => $r->id,
            'entity' => $r->moneyAccount->entity->code,
            'account' => $r->moneyAccount->name,
            'account_id' => $r->money_account_id,
            'date' => $r->date->toDateString(),
            'amount' => Money::str(Money::of($r->amount)),
            'currency' => $r->moneyAccount->currency_code,
            'description' => $r->description,
            'reference' => $r->reference,
            'counterparty' => $r->counterparty_name,
            'status' => $r->status,
            'possible_duplicate' => $r->status === 'duplicate' || $r->flagged_duplicate,
            // How most lines of the same payee were booked before in these books.
            'suggestion' => isset($suggestions[$r->id]) ? [
                'category_id' => $suggestions[$r->id]['categoryId'], 'category' => $suggestions[$r->id]['category'],
                'counterparty_id' => $suggestions[$r->id]['counterpartyId'], 'counterparty' => $suggestions[$r->id]['counterparty'],
                'refund' => $suggestions[$r->id]['refund'],
                'because' => $suggestions[$r->id]['rule'] !== null
                    ? "a rule someone made for: {$suggestions[$r->id]['rule']}"
                    : "{$suggestions[$r->id]['count']} of {$suggestions[$r->id]['of']} earlier lines of this payee",
            ] : null,
            'entry' => $r->journalEntry ? ['id' => $r->journalEntry->id, 'number' => $r->journalEntry->number, 'status' => $r->journalEntry->status->value] : null,
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Entity id or code.'),
            'account' => $schema->integer()->description('Money account id.'),
            'status' => $schema->string()->enum(self::STATUSES)->description('waiting (default: pending + possible duplicates), pending, duplicate, booked or ignored.'),
            'from' => $schema->string()->description('YYYY-MM-DD'),
            'to' => $schema->string()->description('YYYY-MM-DD'),
            'limit' => $schema->integer()->description('1–200, default 50'),
        ];
    }
}
