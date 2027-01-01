<?php

namespace App\People;

use App\Documents\DocumentTypes;
use App\Enums\AgreementStatus;
use App\Enums\CompensationPeriod;
use App\Enums\EngagementStatus;
use App\Enums\EngagementType;
use App\Enums\Permission;
use App\Enums\TimeOffType;
use App\Models\Agreement;
use App\Models\Compensation;
use App\Models\Currency;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\TimeOff\PeopleCalendar;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;

/**
 * Engagements, pay and agreements of a person, filtered by what the viewer
 * may see per entity; null for the parts whose module is off. Salary amounts need compensation.view in the
 * engagement's entity (or being that person).
 */
final class PersonEngagementData
{
    /** @return array<string, mixed> */
    public function forShow(User $user, Person $person): array
    {
        $self = PeopleAccess::isSelf($user, $person);
        // On your own record, HR notes, pay notes and draft agreements are
        // HR's work in progress: hidden unless you manage people in that
        // entity (people.view alone, e.g. a manager, is not enough).
        $hideHr = fn (int $entityId): bool => $self && ! $user->can(Permission::PeopleManage->value, $entityId);
        $visibleEntities = $self ? null : $user->access()->entityIdsWith(Permission::PeopleView);

        $employment = Modules::on(Module::Employment);
        $engagements = ! $employment ? new Collection : $person->engagements()->with(['entity:id,code,name,annual_leave_days,notice_period_days', 'manager:id,legal_name,preferred_name', 'compensations'])
            ->when($visibleEntities !== null, fn ($q) => $q->whereIn('entity_id', $visibleEntities))
            ->get();

        $agreements = ! Modules::on(Module::Agreements) ? null : Agreement::query()->where('person_id', $person->id)->with('entity:id,code')
            ->orderByDesc('created_at')->get()
            ->filter(fn (Agreement $a) => $a->status === AgreementStatus::Draft && $hideHr($a->entity_id)
                ? false
                : ($user->can(Permission::AgreementsManage->value, $a->entity_id) || $user->can(Permission::PeopleView->value, $a->entity_id)
                    || ($self && $a->status !== AgreementStatus::Draft)));

        $canManagePayout = PeopleAccess::can($user, $person, Permission::PeopleManage);

        return [
            'engagements' => $engagements->map(fn (Engagement $e) => [
                'id' => $e->id,
                'entity' => ['id' => $e->entity->id, 'code' => $e->entity->code, 'name' => $e->entity->name],
                'type' => $e->type->value,
                'typeLabel' => $e->type->label(),
                'title' => $e->title,
                'department' => $e->department,
                'manager' => $e->manager ? ['id' => $e->manager->id, 'name' => $e->manager->displayName()] : null,
                'startDate' => $e->start_date->toDateString(),
                'endDate' => $e->end_date?->toDateString(),
                'probationEnd' => $e->probation_end?->toDateString(),
                'status' => $e->status->value,
                'statusLabel' => $e->status->label(),
                'workLocation' => $e->work_location,
                'fte' => (string) $e->fte,
                // The policy that applies: their own, else the company's.
                'annualLeaveDays' => $e->annual_leave_days,
                'noticePeriodDays' => $e->notice_period_days,
                'policy' => ['annualLeaveDays' => $e->entity->annual_leave_days, 'noticePeriodDays' => $e->entity->notice_period_days],
                'notes' => $hideHr($e->entity_id) ? null : $e->notes,
                'canManage' => $user->can(Permission::PeopleManage->value, $e->entity_id),
                'canManagePay' => $user->can(Permission::CompensationManage->value, $e->entity_id),
                // Pay is visible to the person and to compensation.view holders.
                'compensations' => ($self || $user->can(Permission::CompensationView->value, $e->entity_id))
                    ? $e->compensations->map(fn (Compensation $c) => [
                        'id' => $c->id,
                        'amount' => (string) BigDecimal::of($c->amount)->strippedOfTrailingZeros(),
                        'currency' => $c->currency_code,
                        'period' => $c->period->value,
                        'periodLabel' => $c->period->label(),
                        'isGross' => $c->is_gross,
                        'payoutMethod' => $c->payout_method,
                        'effectiveFrom' => $c->effective_from->toDateString(),
                        'effectiveTo' => $c->effective_to?->toDateString(),
                        'notes' => $hideHr($e->entity_id) ? null : $c->notes,
                        'isActive' => $c->isActiveOn(),
                    ])->values()->all()
                    : null,
            ])->values(),
            'agreements' => $agreements?->map(fn (Agreement $a) => [
                'id' => $a->id,
                'title' => $a->title,
                'type' => DocumentTypes::label($a->type),
                'status' => $a->status->value,
                'statusLabel' => $a->status->label(),
                'entity' => $a->entity->code,
                'effectiveDate' => $a->effective_date?->toDateString(),
                'expiryDate' => $a->expiry_date?->toDateString(),
            ])->values(),
            'timeOff' => PeopleCalendar::forPerson($user, $person),
            'timeOffTypes' => TimeOffType::options(),
            'payout' => $employment && ($canManagePayout || $self) ? [
                'current' => $person->payout_details,
                'pending' => $person->payout_pending,
                'pendingAt' => $person->payout_pending_at?->toIso8601String(),
                // False: changed outside the app (PayoutSeal).
                'currentIntact' => $person->payoutIntact(),
                'pendingIntact' => $person->payoutPendingIntact(),
                // Not your own bank details (unless an owner with no one else to ask).
                'canApprove' => $canDecide = PeopleAccess::canDecidePayout($user, $person),
                'selfApproval' => $canDecide && $self,
            ] : null,
            'engagementOptions' => ! $employment ? null : [
                'entities' => Entity::query()->accessibleBy($user, Permission::PeopleManage)->selectable($engagements->pluck('entity_id'))->orderBy('code')->get(['id', 'code', 'name']),
                'types' => EngagementType::options(),
                'statuses' => EngagementStatus::options(),
                'periods' => CompensationPeriod::options(),
                'currencies' => Currency::query()->where('is_active', true)->orderByRaw("case when kind = 'fiat' then 0 else 1 end")->orderBy('code')->pluck('code'),
            ],
            'canCreateAgreement' => $user->access()->canAnywhere(Permission::AgreementsManage),
        ];
    }
}
