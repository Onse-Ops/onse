<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Engagement;
use App\Models\User;
use App\Modules\Module;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-employees')]
#[IsReadOnly]
#[Description('People engaged by the entities you can see: name, title, type, dates and status. No personal identifiers or pay.')]
class ListEmployeesTool extends OnseTool
{
    public function modules(): array
    {
        return [Module::Employment];
    }

    protected function run(Request $request, User $user): Response
    {
        $ids = $request->get('entity') !== null
            ? [$this->entity($user, $request->get('entity'), Permission::PeopleView)->id]
            : $user->access()->entityIdsWith(Permission::PeopleView);
        if ($ids === []) {
            return $this->json([]);
        }

        $engagements = Engagement::query()->with(['person:id,legal_name,preferred_name,email', 'entity:id,code'])
            ->when($ids !== null, fn ($q) => $q->whereIn('entity_id', $ids))
            ->when(! $request->get('include_ended'), fn ($q) => $q->where(fn ($w) => $w->whereNull('end_date')->orWhereDate('end_date', '>=', now()->toDateString())))
            ->orderBy('entity_id')->get();

        return $this->json($engagements->map(fn (Engagement $e) => [
            'person' => $e->person->displayName(), 'email' => $e->person->email, 'entity' => $e->entity->code, 'title' => $e->title,
            'type' => $e->type->value, 'status' => $e->status->value, 'start' => $e->start_date->toDateString(), 'end' => $e->end_date?->toDateString(),
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Entity id or code.'),
            'include_ended' => $schema->boolean()->description('Include engagements that already ended.'),
        ];
    }
}
