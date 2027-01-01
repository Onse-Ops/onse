<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\BudgetVersion;
use App\Models\PnlLine;
use App\Models\User;
use App\Modules\Module;
use App\Pnl\Budgets;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set-budget')]
#[Description('Fill a draft budget from a spreadsheet: one item per entity, P&L line (code from reference-data) and month, amount as positive income or cost in the entity currency. Give version (id) or year + name (a new version is created; needs budget.edit for all entities).')]
class SetBudgetTool extends BatchTool
{
    protected const MAX_ITEMS = 2000;

    private ?BudgetVersion $version = null;

    public function modules(): array
    {
        return [Module::Budgets];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $version = $this->version($request, $user);
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::BudgetEdit);
        Gate::forUser($user)->authorize(Permission::BudgetEdit->value, $entity);
        $this->validate($item, ['line' => ['required', 'string', 'max:64'], 'month' => ['required', 'date_format:Y-m'], 'amount' => ['required', 'string', 'max:64']]);
        $line = PnlLine::query()->where('code', (string) ($item['line'] ?? ''))->where('kind', 'line')->first();
        if ($line === null) {
            throw new LedgerException(__('No P&L line “:ref” (see reference-data).', ['ref' => (string) ($item['line'] ?? '')]), 'line');
        }

        app(Budgets::class)->save($version, $entity, [$line->id => [(string) $item['month'] => (string) $item['amount']]]);

        return ['version_id' => $version->id];
    }

    private function version(Request $request, User $user): BudgetVersion
    {
        // A version created by an item that then failed was rolled back with it.
        if ($this->version !== null && BudgetVersion::query()->whereKey($this->version->id)->exists()) {
            return $this->version;
        }
        if (filled($request->get('version'))) {
            return $this->version = BudgetVersion::query()->whereKey((int) $request->get('version'))->first()
                ?? throw new LedgerException(__('No budget version :id (see reference-data).', ['id' => (int) $request->get('version')]), 'version');
        }
        $year = (int) $request->get('year');
        $name = trim((string) $request->get('name', "{$year} Budget"));
        if ($year < 2000 || $year > 2100 || $name === '' || mb_strlen($name) > 120) {
            throw new LedgerException(__('Give version, or year and name.'), 'version');
        }

        $existing = BudgetVersion::query()->where('year', $year)->where('name', $name)->first();
        if ($existing) {
            return $this->version = $existing;
        }
        Gate::forUser($user)->authorize(Permission::BudgetEdit->value);

        return $this->version = app(Budgets::class)->create($year, $name, $user);
    }

    protected function extraSchema(JsonSchema $schema): array
    {
        return [
            'version' => $schema->integer()->description('Budget version id, or…'),
            'year' => $schema->integer()->description('…fiscal year (named by its start year)'),
            'name' => $schema->string()->description('…and version name, e.g. "2027 Budget v1"'),
        ];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'line' => $schema->string()->description('P&L line code, e.g. payroll, software, revenue')->required(),
            'month' => $schema->string()->description('YYYY-MM')->required(),
            'amount' => $schema->string()->required(),
        ];
    }
}
