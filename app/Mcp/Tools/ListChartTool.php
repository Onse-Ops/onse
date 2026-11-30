<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Mcp\Support\Resolve;
use App\Models\GlAccount;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-chart')]
#[IsReadOnly]
#[Description('Chart of accounts of an entity: code, name, type (asset, liability, equity, revenue, expense), whether it can be posted to and used as an expense/income category. Use codes as categories.')]
class ListChartTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $entity = Resolve::entity($user, $request->get('entity'), Permission::FinanceView);

        return $this->json(GlAccount::query()->where('entity_id', $entity->id)->where('is_active', true)->orderBy('code')->get()->map(fn (GlAccount $a) => [
            'code' => $a->code, 'name' => $a->name, 'type' => $a->type->value, 'postable' => $a->is_postable,
            'category' => $a->is_postable && in_array($a->type->value, ['revenue', 'expense'], true) && $a->currency_code === null && $a->system_key === null,
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['entity' => $schema->string()->description('Entity code or id.')->required()];
    }
}
