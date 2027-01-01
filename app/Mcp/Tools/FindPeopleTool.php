<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Like;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('find-people')]
#[IsReadOnly]
#[Description('Search the people directory by name or email: id, names, email, and engagements (entity, title, dates). No personal identifiers.')]
class FindPeopleTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $search = trim((string) $request->get('search', ''));
        $entityIds = $user->access()->entityIdsWith(Permission::PeopleView);

        $employment = Modules::on(Module::Employment);

        return $this->json(Person::query()->visibleTo($user, Permission::PeopleView)->whereNull('archived_at')->when($employment, fn ($q) => $q->with(['engagements' => fn ($q) => $q->when($entityIds !== null, fn ($q) => $q->whereIn('entity_id', $entityIds)), 'engagements.entity:id,code']))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search) {
                foreach (['legal_name', 'preferred_name', 'email'] as $column) {
                    Like::orWhereContains($w, $column, $search);
                }
            }))
            ->orderBy('legal_name')->limit(100)->get()->map(fn (Person $p) => [
                'id' => $p->id, 'legal_name' => $p->legal_name, 'preferred_name' => $p->preferred_name, 'email' => $p->email,
                ...(! $employment ? [] : ['engagements' => $p->engagements->map(fn ($e) => ['entity' => $e->entity->code, 'title' => $e->title, 'type' => $e->type->value, 'start' => $e->start_date->toDateString(), 'end' => $e->end_date?->toDateString()])->values()]),
            ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['search' => $schema->string()->description('Part of a name or email.')];
    }
}
