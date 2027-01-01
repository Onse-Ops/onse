<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Equity\Vesting;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Mcp\Support\Resolve;
use App\Models\EquityGrant;
use App\Models\EquityPlan;
use App\Models\User;
use App\Modules\Module;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add-equity-grants')]
#[Description('Record option/RSU/share grants from a grant register: person, plan (created with pool_size when missing), quantity, strike, dates and vesting terms. The pool cannot be oversubscribed.')]
class AddEquityGrantsTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Equity];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::EquityManage);
        Gate::forUser($user)->authorize(Permission::EquityManage->value, $entity);
        $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);
        if (! in_array($entity->id, $person->relatedEntityIds(), true)) {
            throw ValidationException::withMessages(['person' => __('Choose a person connected to this entity.')]);
        }

        $planName = trim((string) ($item['plan'] ?? ''));
        $plan = EquityPlan::query()->where('entity_id', $entity->id)->whereRaw('lower(name) = ?', [mb_strtolower($planName)])->lockForUpdate()->first();
        if ($plan === null) {
            $this->validate($item, ['plan' => ['required', 'string', 'max:255'], 'pool_size' => ['required', 'integer', 'min:1', 'max:1000000000000'], 'share_class' => ['nullable', 'string', 'max:64']]);
            $plan = EquityPlan::query()->create(['entity_id' => $entity->id, 'name' => $planName, 'pool_size' => (int) $item['pool_size'], 'share_class' => $item['share_class'] ?? null]);
        }

        $data = $this->validate([...$item, 'cliff_months' => $item['cliff_months'] ?? 12, 'total_months' => $item['total_months'] ?? 48, 'frequency_months' => $item['frequency_months'] ?? 1, 'vesting_start' => $item['vesting_start'] ?? ($item['grant_date'] ?? null)], [
            'type' => ['required', Rule::in(EquityGrant::TYPES)],
            'quantity' => ['required', 'integer', 'min:1'],
            'grant_date' => ['required', 'date_format:Y-m-d'],
            'vesting_start' => ['required', 'date_format:Y-m-d'],
            'cliff_months' => ['required', 'integer', 'min:0', 'max:120'],
            'total_months' => ['required', 'integer', 'min:0', 'max:240', 'gte:cliff_months'],
            'frequency_months' => ['required', Rule::in([1, 3, 6, 12])],
            'strike_price' => ['nullable', 'string', 'max:64'],
            'strike_currency' => ['nullable', 'required_with:strike_price', 'exists:currencies,code'],
            'acceleration' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $strike = filled($item['strike_price'] ?? null)
            ? Money::str(app(OperationSupport::class)->amount((string) $item['strike_price'], 'strike_price', (string) $data['strike_currency']))
            : null;

        $vesting = app(Vesting::class);
        $granted = $plan->grants()->with('events')->get()->sum(fn (EquityGrant $g) => $g->quantity - $vesting->summary($g, CarbonImmutable::today())['forfeited']);
        if ($granted + (int) $data['quantity'] > $plan->pool_size) {
            throw ValidationException::withMessages(['quantity' => __('Only :n left in the pool.', ['n' => $plan->pool_size - $granted])]);
        }

        $grant = $plan->grants()->create([...$data, 'person_id' => $person->id, 'strike_price' => $strike, 'strike_currency' => $strike ? $data['strike_currency'] : null]);

        return ['grant_id' => $grant->id, 'plan_id' => $plan->id];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'plan' => $schema->string()->description('Plan name, e.g. ESOP 2025')->required(),
            'pool_size' => $schema->integer()->description('Only to create a new plan'),
            'share_class' => $schema->string(),
            'person' => $schema->string()->description('Email, exact name or id')->required(),
            'type' => $schema->string()->enum(EquityGrant::TYPES)->required(),
            'quantity' => $schema->integer()->required(),
            'strike_price' => $schema->string(),
            'strike_currency' => $schema->string(),
            'grant_date' => $schema->string()->required(),
            'vesting_start' => $schema->string(),
            'cliff_months' => $schema->integer(),
            'total_months' => $schema->integer(),
            'frequency_months' => $schema->integer()->enum([1, 3, 6, 12]),
            'acceleration' => $schema->string(),
            'notes' => $schema->string(),
        ];
    }
}
