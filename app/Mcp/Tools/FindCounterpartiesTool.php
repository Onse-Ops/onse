<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Counterparty;
use App\Models\User;
use App\Support\Like;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('find-counterparties')]
#[IsReadOnly]
#[Description('Search vendors and customers by name (or list all): id, name, kind, website, login, email, tax id, country.')]
class FindCounterpartiesTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        if (! $user->access()->canAnywhere(Permission::FinanceView)) {
            throw new AuthorizationException;
        }
        $search = trim((string) $request->get('search', ''));

        return $this->json(Counterparty::query()->whereNull('archived_at')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => Like::orWhereContains($w, 'name', $search)))
            ->orderBy('name')->limit(200)->get()->map(fn (Counterparty $c) => [
                'id' => $c->id, 'name' => $c->name, 'kind' => $c->kind->value, 'website' => $c->website, 'login' => $c->login,
                'email' => $c->email, 'tax_id' => $c->tax_id, 'country' => $c->country,
            ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['search' => $schema->string()->description('Part of the name.')];
    }
}
