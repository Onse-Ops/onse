<?php

namespace App\Mcp\Tools;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Models\Counterparty;
use App\Models\User;
use App\Support\Like;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('find-counterparties')]
#[IsReadOnly]
#[Description('Search vendors and customers by name (or list all): id, name, kind, website, login, email, tax id, country, and how they were usually booked before (category, entity, money account) — reuse that for a new payment to them.')]
class FindCounterpartiesTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        if (! $user->access()->canAnywhere(Permission::FinanceView)) {
            throw new AuthorizationException;
        }
        $search = trim((string) $request->get('search', ''));

        $found = Counterparty::query()->whereNull('archived_at')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => Like::orWhereContains($w, 'name', $search)))
            ->orderBy('name')->limit(200)->get();
        $history = $this->history($user, array_values($found->pluck('id')->map(fn ($id) => (int) $id)->all()));

        return $this->json($found->map(fn (Counterparty $c) => array_filter([
            'id' => $c->id, 'name' => $c->name, 'kind' => $c->kind->value, 'website' => $c->website, 'login' => $c->login,
            'email' => $c->email, 'tax_id' => $c->tax_id, 'country' => $c->country,
            // How they were booked before: reuse it for a new payment.
            'usually_booked' => $history[$c->id] ?? null,
        ], fn ($v) => $v !== null))->values()->all());
    }

    /**
     * Per counterparty, the categories and money accounts their past entries
     * used (most used first), in entities the user reads.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array<string, mixed>>>
     */
    private function history(User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $entities = $user->access()->entityIdsWith(Permission::FinanceView);
        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->join('entities as n', 'n.id', '=', 'e.entity_id')
            ->whereIn('l.counterparty_id', $ids)
            ->whereIn('a.type', [AccountType::Expense->value, AccountType::Revenue->value])
            ->whereNull('e.reversal_of_id')
            ->when($entities !== null, fn ($q) => $q->whereIn('e.entity_id', $entities))
            ->groupBy('l.counterparty_id', 'n.code', 'a.code', 'a.name', 'a.type')
            ->selectRaw('l.counterparty_id, n.code as entity, a.code, a.name, a.type, count(*) as times, max(e.date) as last')
            ->orderByDesc('times')->get();

        // The money account on the same entries.
        $accounts = DB::table('journal_lines as l')
            ->join('journal_lines as m', 'm.journal_entry_id', '=', 'l.journal_entry_id')
            ->join('money_accounts as ma', 'ma.gl_account_id', '=', 'm.gl_account_id')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereIn('l.counterparty_id', $ids)
            ->whereNull('e.reversal_of_id')
            ->when($entities !== null, fn ($q) => $q->whereIn('e.entity_id', $entities))
            ->groupBy('l.counterparty_id', 'ma.id', 'ma.name')
            ->selectRaw('l.counterparty_id, ma.id, ma.name, count(*) as times')
            ->orderByDesc('times')->get()->groupBy('counterparty_id');

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->counterparty_id;
            if (count($out[$id] ?? []) >= 3) {
                continue;
            }
            $account = $accounts[$id][0] ?? null;
            $out[$id][] = [
                'entity' => $r->entity, 'type' => $r->type === AccountType::Expense->value ? 'expense' : 'income',
                'category' => $r->code, 'category_name' => $r->name, 'times' => (int) $r->times, 'last' => substr((string) $r->last, 0, 10),
                'account' => $account ? ['id' => (int) $account->id, 'name' => $account->name] : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['search' => $schema->string()->description('Part of the name.')];
    }
}
