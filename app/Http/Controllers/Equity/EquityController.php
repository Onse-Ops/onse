<?php

namespace App\Http\Controllers\Equity;

use App\Enums\AgreementStatus;
use App\Enums\Permission;
use App\Equity\Vesting;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Models\Agreement;
use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Models\EquityEvent;
use App\Models\EquityGrant;
use App\Models\EquityPlan;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\CurrentEntity;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Equity plans, grants and the cap table (PRD §7.6): equity.view /
 * equity.manage per entity. People see their own grants in the portal.
 */
class EquityController extends Controller
{
    public function __construct(private readonly Vesting $vesting) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::EquityView), 403);
        $entities = Entity::query()->accessibleBy($user, Permission::EquityView)->orderBy('code')->get(['id', 'code', 'name']);
        $entity = $entities->firstWhere('id', $request->integer('entity') ?: CurrentEntity::id($request)) ?? $entities->first();
        $today = CarbonImmutable::today();

        $plans = $entity ? EquityPlan::query()->with(['grants.person', 'grants.events'])->where('entity_id', $entity->id)->orderBy('name')->get() : collect();
        $structure = Modules::on(Module::Structure);
        $holders = $entity && $structure ? EntityOwnership::query()->with(['ownerEntity:id,code,name', 'ownerPerson:id,legal_name,preferred_name'])
            ->where('entity_id', $entity->id)->activeOn($today)->get() : collect();
        $issued = $structure && $holders->every(fn (EntityOwnership $o) => $o->shares !== null) ? (int) $holders->sum('shares') : null;
        $pool = (int) $plans->sum('pool_size');
        $diluted = $issued !== null ? $issued + $pool : null;
        $pct = fn (int $n) => $diluted ? (string) Money::of($n)->multipliedBy(100)->dividedBy($diluted, 2, RoundingMode::HalfUp) : null;

        return Inertia::render('equity/index', [
            'entities' => $entities,
            'entity' => $entity ? ['id' => $entity->id, 'code' => $entity->code, 'name' => $entity->name] : null,
            'capTable' => [
                'holders' => $holders->map(fn (EntityOwnership $o) => [
                    'name' => $o->ownerEntity !== null ? $o->ownerEntity->code : ($o->ownerPerson !== null ? $o->ownerPerson->displayName() : '—'),
                    'shareClass' => $o->share_class,
                    'shares' => $o->shares,
                    'percentage' => (string) Money::of($o->percentage)->strippedOfTrailingZeros(),
                    'diluted' => $o->shares !== null ? $pct($o->shares) : null,
                ])->values(),
                'pool' => $pool,
                'poolDiluted' => $pct($pool),
                'issued' => $issued,
            ],
            'plans' => $plans->map(function (EquityPlan $p) use ($today) {
                $granted = 0;
                $vested = 0;
                $exercised = 0;
                $grants = $p->grants->sortBy('grant_date')->map(function (EquityGrant $g) use ($today, &$granted, &$vested, &$exercised) {
                    $s = $this->vesting->summary($g, $today);
                    $granted += $g->quantity - $s['forfeited'];
                    $vested += $s['vested'];
                    $exercised += $s['exercised'];

                    return ['id' => $g->id, 'person' => $g->person->displayName(), 'type' => $g->type, 'quantity' => $g->quantity, 'grantDate' => $g->grant_date->toDateString(), 'cancelled' => $g->cancelled_on !== null && ! $g->cancelled_on->greaterThan($today), ...$s];
                })->values();

                return [
                    'id' => $p->id, 'name' => $p->name, 'shareClass' => $p->share_class, 'poolSize' => $p->pool_size, 'notes' => $p->notes,
                    'granted' => $granted, 'vested' => $vested, 'exercised' => $exercised, 'available' => $p->pool_size - $granted,
                    'grants' => $grants,
                ];
            })->values(),
            'people' => $entity && $user->can(Permission::EquityManage->value, $entity)
                ? Person::query()->whereNull('archived_at')->relatedToEntities([$entity->id])->orderBy('legal_name')->get()->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->displayName()])
                : [],
            'agreements' => $entity && $user->can(Permission::EquityManage->value, $entity)
                ? Agreement::query()->where('entity_id', $entity->id)->whereNotNull('person_id')->where('status', AgreementStatus::Signed->value)->orderByDesc('id')->get(['id', 'title', 'person_id'])
                : [],
            'canManage' => $entity !== null && $user->can(Permission::EquityManage->value, $entity),
        ]);
    }

    public function storePlan(Request $request): RedirectResponse
    {
        $data = $this->planData($request);
        Gate::authorize(Permission::EquityManage->value, (int) $data['entity_id']);
        EquityPlan::query()->create($data);

        return back();
    }

    public function updatePlan(Request $request, EquityPlan $plan): RedirectResponse
    {
        Gate::authorize(Permission::EquityManage->value, $plan->entity_id);
        $data = $this->planData($request);
        unset($data['entity_id']);
        DB::transaction(function () use ($plan, $data) {
            // Same lock as storeGrant, so a grant cannot slip in while the pool shrinks.
            $plan = EquityPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $today = CarbonImmutable::today();
            $granted = $plan->grants()->with('events')->get()->sum(fn (EquityGrant $g) => $g->quantity - $this->vesting->summary($g, $today)['forfeited']);
            if ((int) $data['pool_size'] < $granted) {
                throw ValidationException::withMessages(['pool_size' => __('The pool cannot be smaller than what is granted (:n).', ['n' => $granted])]);
            }
            $plan->update($data);
        });

        return back();
    }

    public function storeGrant(Request $request, EquityPlan $plan): RedirectResponse
    {
        Gate::authorize(Permission::EquityManage->value, $plan->entity_id);
        $data = $this->grantData($request, $plan);

        DB::transaction(function () use ($plan, $data) {
            // Serialise grants of a plan so the pool cannot be oversubscribed.
            $plan = EquityPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $today = CarbonImmutable::today();
            $granted = $plan->grants()->with('events')->get()->sum(fn (EquityGrant $g) => $g->quantity - $this->vesting->summary($g, $today)['forfeited']);
            if ($granted + (int) $data['quantity'] > $plan->pool_size) {
                throw ValidationException::withMessages(['quantity' => __('Only :n left in the pool.', ['n' => $plan->pool_size - $granted])]);
            }
            $plan->grants()->create($data);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Grant recorded.')]);

        return back();
    }

    public function showGrant(Request $request, EquityGrant $grant): Response
    {
        /** @var User $user */
        $user = $request->user();
        $grant->load(['plan.entity', 'person', 'events.creator:id,name', 'agreement:id,title']);
        $canView = $user->can(Permission::EquityView->value, $grant->plan->entity_id);
        abort_unless($canView || ($grant->person->user_id !== null && $grant->person->user_id === $user->id), 403);

        return Inertia::render('equity/grant', [
            'grant' => [
                'id' => $grant->id,
                'person' => $grant->person->displayName(),
                'plan' => $grant->plan->name,
                'entity' => $grant->plan->entity->code,
                'type' => $grant->type,
                'quantity' => $grant->quantity,
                'strikePrice' => $grant->strike_price !== null ? (string) Money::of($grant->strike_price)->strippedOfTrailingZeros() : null,
                'strikeCurrency' => $grant->strike_currency,
                'grantDate' => $grant->grant_date->toDateString(),
                'vestingStart' => $grant->vesting_start->toDateString(),
                'cliffMonths' => $grant->cliff_months,
                'totalMonths' => $grant->total_months,
                'frequencyMonths' => $grant->frequency_months,
                'acceleration' => $grant->acceleration,
                'cancelledOn' => $grant->cancelled_on?->toDateString(),
                'agreement' => $grant->agreement && Modules::on(Module::Agreements) ? ['id' => $grant->agreement->id, 'title' => $grant->agreement->title] : null,
                'summary' => $this->vesting->summary($grant, CarbonImmutable::today()),
                'schedule' => $this->vesting->schedule($grant),
                'events' => $grant->events->sortBy('date')->map(fn (EquityEvent $e) => ['id' => $e->id, 'type' => $e->type, 'date' => $e->date->toDateString(), 'quantity' => $e->quantity, 'notes' => $e->notes, 'by' => $e->creator?->name])->values(),
            ],
            'canManage' => $user->can(Permission::EquityManage->value, $grant->plan->entity_id),
        ]);
    }

    public function exercise(Request $request, EquityGrant $grant): RedirectResponse
    {
        Gate::authorize(Permission::EquityManage->value, $grant->plan->entity_id);
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'notes' => ['nullable', 'string', 'max:2000']]);

        $this->call(fn () => $this->vesting->exercise($grant, (int) $data['quantity'], CarbonImmutable::parse($data['date']), $data['notes'] ?? null, $request->user()?->id));
        activity('equity')->causedBy($request->user())->performedOn($grant)->withProperties($data)->event('exercised')->log('exercised');

        return back();
    }

    public function cancel(Request $request, EquityGrant $grant): RedirectResponse
    {
        Gate::authorize(Permission::EquityManage->value, $grant->plan->entity_id);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'notes' => ['nullable', 'string', 'max:2000']]);

        $this->call(fn () => $this->vesting->cancel($grant, CarbonImmutable::parse($data['date']), $data['notes'] ?? null, $request->user()?->id));

        return back();
    }

    /** @return array<string, mixed> */
    private function planData(Request $request): array
    {
        return $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'name' => ['required', 'string', 'max:255'],
            'share_class' => ['nullable', 'string', 'max:64'],
            'pool_size' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function grantData(Request $request, EquityPlan $plan): array
    {
        $data = $request->validate([
            'person_id' => ['required', 'integer', 'exists:persons,id'],
            'agreement_id' => ['nullable', 'integer'],
            'type' => ['required', Rule::in(EquityGrant::TYPES)],
            'quantity' => ['required', 'integer', 'min:1'],
            'strike_price' => ['nullable', 'string', 'max:40'],
            'strike_currency' => ['nullable', 'required_with:strike_price', 'string', 'exists:currencies,code'],
            'grant_date' => ['required', 'date_format:Y-m-d'],
            'vesting_start' => ['required', 'date_format:Y-m-d'],
            'cliff_months' => ['required', 'integer', 'min:0', 'max:120'],
            'total_months' => ['required', 'integer', 'min:0', 'max:240', 'gte:cliff_months'],
            'frequency_months' => ['required', Rule::in([1, 3, 6, 12])],
            'acceleration' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $person = Person::query()->whereKey($data['person_id'])->firstOrFail();
        if (! in_array($plan->entity_id, $person->relatedEntityIds(), true)) {
            throw ValidationException::withMessages(['person_id' => __('Choose a person connected to this entity.')]);
        }
        if (filled($data['agreement_id'] ?? null) && ! Agreement::query()->whereKey($data['agreement_id'])->where('entity_id', $plan->entity_id)->where('person_id', $person->id)->exists()) {
            throw ValidationException::withMessages(['agreement_id' => __('Choose an agreement of this person in this entity.')]);
        }
        if (filled($data['strike_price'] ?? null)) {
            $data['strike_price'] = Money::str($this->call(fn () => app(OperationSupport::class)->amount($data['strike_price'], 'strike_price', (string) $data['strike_currency'])));
        } else {
            $data['strike_price'] = null;
            $data['strike_currency'] = null;
        }

        return $data;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }
}
