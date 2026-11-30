<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-entities')]
#[IsReadOnly]
#[Description('Entities you can see: id, code, name, legal name, country, functional currency, fiscal-year start. Use the code to refer to an entity in other tools.')]
class ListEntitiesTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        return $this->json(Entity::query()->accessibleBy($user, Permission::EntitiesView)->orderBy('code')->get()->map(fn (Entity $e) => [
            'id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'legal_name' => $e->legal_name, 'country' => $e->country,
            'currency' => $e->functional_currency, 'fiscal_year_start_month' => $e->fiscal_year_start_month, 'status' => $e->status->value,
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
