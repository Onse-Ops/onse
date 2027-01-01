<?php

namespace App\Mcp\Tools;

use App\Actions\Holding\SaveOwnership;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\User;
use App\Modules\Module;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add-shareholdings')]
#[Description('Record who owns an entity (a person or another entity), e.g. from a shareholder register: percentage, shares, class, dates. The same checks as the app apply: no circular ownership, at most 100% on any day.')]
class AddShareholdingsTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Structure];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::EntitiesManage);
        Gate::forUser($user)->authorize(Permission::EntitiesManage->value, $entity);
        $ownerEntity = filled($item['owner_entity'] ?? null) ? Resolve::entity($user, $item['owner_entity'], Permission::EntitiesView, 'owner_entity') : null;
        $ownerPerson = filled($item['owner_person'] ?? null) ? Resolve::person($user, $item['owner_person'], Permission::PeopleView, 'owner_person') : null;
        if (($ownerEntity === null) === ($ownerPerson === null)) {
            throw new LedgerException(__('Give exactly one owner: owner_entity or owner_person.'), 'owner');
        }
        $data = $this->validate($item, [
            'percentage' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,4'],
            'share_class' => ['nullable', 'string', 'max:64'],
            'shares' => ['nullable', 'integer', 'min:1'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $ownership = app(SaveOwnership::class)->handle($entity, [...$data, 'owner_entity_id' => $ownerEntity?->id, 'owner_person_id' => $ownerPerson?->id]);

        return ['id' => $ownership->id];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('The owned entity (code)')->required(),
            'owner_entity' => $schema->string()->description('Owner entity code, or…'),
            'owner_person' => $schema->string()->description('…owner person (email, exact name or id)'),
            'percentage' => $schema->number()->required(),
            'shares' => $schema->integer(),
            'share_class' => $schema->string(),
            'effective_from' => $schema->string()->description('YYYY-MM-DD')->required(),
            'effective_to' => $schema->string(),
            'notes' => $schema->string(),
        ];
    }
}
