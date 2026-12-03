<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-transactions')]
#[IsReadOnly]
#[Description('Journal entries (newest first) with their lines. Filter by entity, date range, type and status. Mistakes that were reversed (the entry and its reversal) are left out unless include_reversed is true.')]
class ListTransactionsTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'entity' => ['nullable'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'string'],
            'status' => ['nullable', 'in:draft,posted'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'include_reversed' => ['nullable', 'boolean'],
        ]);
        $ids = isset($data['entity']) ? [$this->entity($user, $data['entity'], Permission::FinanceView)->id] : Entity::query()->accessibleBy($user, Permission::FinanceView)->pluck('id')->all();

        $entries = JournalEntry::query()->with(['entity:id,code,functional_currency', 'lines.account:id,code,name'])
            ->whereIn('entity_id', $ids)
            ->when(! ($data['include_reversed'] ?? false), fn ($q) => $q->whereNull('reversal_of_id')->whereDoesntHave('reversedBy'))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('date')->orderByDesc('id')->limit((int) ($data['limit'] ?? 25))->get();

        return $this->json($entries->map(fn (JournalEntry $e) => [
            'id' => $e->id, 'number' => $e->number, 'entity' => $e->entity->code, 'date' => $e->date->toDateString(),
            'type' => $e->type->value, 'status' => $e->status->value, 'description' => $e->description,
            'total' => (string) $e->lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit), BigDecimal::zero())->strippedOfTrailingZeros(),
            'currency' => $e->entity->functional_currency,
            'lines' => $e->lines->map(fn (JournalLine $l) => [
                'account' => "{$l->account->code} {$l->account->name}",
                'debit' => (string) BigDecimal::of($l->debit)->strippedOfTrailingZeros(),
                'credit' => (string) BigDecimal::of($l->credit)->strippedOfTrailingZeros(),
                'amount' => (string) BigDecimal::of($l->amount)->strippedOfTrailingZeros(),
                'currency' => $l->currency_code,
            ])->values(),
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Entity id or code.'),
            'from' => $schema->string()->description('YYYY-MM-DD'),
            'to' => $schema->string()->description('YYYY-MM-DD'),
            'type' => $schema->string()->enum(['expense', 'income', 'transfer', 'intercompany', 'manual', 'opening_balance', 'reversal', 'payroll_accrual', 'payroll_payment', 'invoice', 'bill', 'invoice_payment']),
            'status' => $schema->string()->enum(['draft', 'posted']),
            'limit' => $schema->integer()->description('1–100, default 25'),
            'include_reversed' => $schema->boolean()->description('Also list reversed entries and their reversals (default false: they cancel out).'),
        ];
    }
}
