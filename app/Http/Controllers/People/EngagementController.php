<?php

namespace App\Http\Controllers\People;

use App\Enums\EngagementStatus;
use App\Enums\EngagementType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Agreement;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\Person;
use App\Models\User;
use App\Notifications\PayoutDetailsChanged;
use App\Payroll\CompensationUsage;
use App\People\PeopleAccess;
use App\People\SaveCompensation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Engagements (people.manage in the entity) and their pay history
 * (compensation.manage in the entity).
 */
class EngagementController extends Controller
{
    public function store(Request $request, Person $person): RedirectResponse
    {
        $data = $this->validated($request);
        Gate::authorize(Permission::PeopleManage->value, (int) $data['entity_id']);
        // Engaging someone connects them to your entity (and so widens your
        // access): you must already be able to see them.
        abort_unless(PeopleAccess::can($request->user(), $person, Permission::PeopleView), 403);

        $person->engagements()->create($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Engagement added.')]);

        return back();
    }

    public function update(Request $request, Engagement $engagement): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $engagement->entity_id);

        $data = $this->validated($request);
        // An engagement stays with its entity (payroll and agreements depend on it).
        unset($data['entity_id']);
        $engagement->update($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Engagement saved.')]);

        return back();
    }

    public function destroy(Engagement $engagement): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $engagement->entity_id);

        if ($engagement->compensations()->exists() || Agreement::query()->where('engagement_id', $engagement->id)->exists()) {
            throw ValidationException::withMessages(['engagement' => __('This engagement has pay or agreements. End it instead of deleting.')]);
        }

        $engagement->delete();

        return back();
    }

    public function storeCompensation(Request $request, Engagement $engagement, SaveCompensation $save): RedirectResponse
    {
        Gate::authorize(Permission::CompensationManage->value, $engagement->entity_id);

        $save->handle($engagement, $request->validate(SaveCompensation::rules()), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pay recorded.')]);

        return back();
    }

    public function updateCompensation(Request $request, Compensation $compensation, SaveCompensation $save): RedirectResponse
    {
        $engagement = $compensation->engagement;
        Gate::authorize(Permission::CompensationManage->value, $engagement->entity_id);

        $save->handle($engagement, $request->validate(SaveCompensation::rules()), $request->user(), $compensation);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pay saved.')]);

        return back();
    }

    public function destroyCompensation(Compensation $compensation): RedirectResponse
    {
        Gate::authorize(Permission::CompensationManage->value, $compensation->engagement->entity_id);

        DB::transaction(fn () => $this->deleteCompensation($compensation));

        return back();
    }

    private function deleteCompensation(Compensation $compensation): void
    {
        CompensationUsage::lock($compensation->engagement_id);
        if (Agreement::query()->where('compensation_id', $compensation->id)->exists()) {
            throw ValidationException::withMessages(['compensation' => __('An agreement refers to this pay. Set an end date instead.')]);
        }
        if (Schema::hasTable('payroll_lines') && DB::table('payroll_lines')->where('compensation_id', $compensation->id)->exists()) {
            throw ValidationException::withMessages(['compensation' => __('This pay was used in payroll. Set an end date instead.')]);
        }
        // A line keeps one record per currency: earlier records of the month count too.
        CompensationUsage::assertDeletable($compensation);

        $compensation->delete();
    }

    /** HR approves (or rejects) payout details a person submitted in the portal. */
    public function decidePayout(Request $request, Person $person): RedirectResponse
    {
        abort_unless(PeopleAccess::canDecidePayout($request->user(), $person), 403);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'pending_at' => ['required', 'string']]);
        $approve = (bool) $data['approve'];

        // Decide exactly the request the reviewer saw.
        if ($person->payout_pending === null || $person->payout_pending_at?->toIso8601String() !== $data['pending_at']) {
            throw ValidationException::withMessages(['payout' => __('The request changed meanwhile. Review it again.')]);
        }
        // Approve only what the person submitted, as they submitted it.
        if ($approve && ! $person->payoutPendingIntact()) {
            throw ValidationException::withMessages(['payout' => __('This request failed the integrity check: it was changed outside the app. Reject it and ask the person to submit their details again.')]);
        }

        if ($approve) {
            $person->payout_details = $person->payout_pending;
        }
        $person->payout_pending = null;
        $person->payout_pending_at = null;
        $person->sealPayout();
        $person->save();

        $event = match (true) {
            ! $approve => 'payout_rejected',
            PeopleAccess::isSelf($request->user(), $person) => 'payout_self_approved',
            default => 'payout_approved',
        };
        activity('people')->causedBy($request->user())->performedOn($person)->event($event)->log($event);
        PayoutDetailsChanged::send($person, $approve ? 'approved' : 'rejected', $person->payout_details);
        Inertia::flash('toast', ['type' => 'success', 'message' => $approve ? __('Payout details approved.') : __('Payout change rejected.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'type' => ['required', Rule::enum(EngagementType::class)],
            'title' => ['required', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'manager_person_id' => ['nullable', 'integer', 'exists:persons,id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            // An ended engagement needs its last day (payroll prorates to it).
            'end_date' => ['nullable', 'required_if:status,'.EngagementStatus::Ended->value, 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'probation_end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'status' => ['required', Rule::enum(EngagementStatus::class)],
            'work_location' => ['nullable', 'string', 'max:255'],
            'fte' => ['required', 'numeric', 'gt:0', 'max:1'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Exceptions to the company's people policy (empty = the company's).
            'annual_leave_days' => ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ], [
            'end_date.required_if' => __('Enter the last day of an ended engagement.'),
        ]);

        // The manager must be someone you can see (no probing of other entities' people).
        if (filled($data['manager_person_id'] ?? null)) {
            /** @var User $user */
            $user = $request->user();
            $manager = Person::query()->whereKey($data['manager_person_id'])->first();
            if ($manager === null || ! PeopleAccess::can($user, $manager, Permission::PeopleView)) {
                throw ValidationException::withMessages(['manager_person_id' => __('Choose a person you can see.')]);
            }
        }

        return $data;
    }
}
