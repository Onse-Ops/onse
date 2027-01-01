<?php

namespace App\Mcp\Tools;

use App\Compliance\DirectorAccess;
use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Mcp\Support\Resolve;
use App\Models\User;
use App\Modules\Module;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add-officers')]
#[Description('Record directors and other officers of an entity (role, title, whether they can sign, dates) — e.g. from a company register extract.')]
class AddOfficersTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Structure];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::EntitiesManage);
        Gate::forUser($user)->authorize(Permission::EntitiesManage->value, $entity);
        $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);
        $data = $this->validate([...$item, 'can_sign' => $item['can_sign'] ?? false], [
            'role' => ['required', Rule::enum(OfficerRole::class)],
            'title' => ['nullable', 'string', 'max:255'],
            'can_sign' => ['required', 'boolean'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DirectorAccess::check($user, $entity, [...$data, 'person_id' => $person->id]);

        return ['id' => $entity->officers()->create([...$data, 'person_id' => $person->id])->id];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'person' => $schema->string()->description('Email, exact name or id')->required(),
            'role' => $schema->string()->enum(array_map(fn ($c) => $c->value, OfficerRole::cases()))->required(),
            'title' => $schema->string(),
            'can_sign' => $schema->boolean(),
            'effective_from' => $schema->string()->required(),
            'effective_to' => $schema->string(),
            'notes' => $schema->string(),
        ];
    }
}
