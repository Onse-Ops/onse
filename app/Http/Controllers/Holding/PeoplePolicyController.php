<?php

namespace App\Http\Controllers\Holding;

use App\Audit\Audit;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\Holiday;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** A company's people policy: leave allowance, notice period, work week, holidays. */
class PeoplePolicyController extends Controller
{
    public function update(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $entity);
        $data = $request->validate([
            'annual_leave_days' => ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
            'leave_carry_over_days' => ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'work_week' => ['required', 'array', 'min:1'],
            'work_week.*' => ['integer', 'between:1,7', 'distinct'],
        ]);
        $week = array_values(array_map('intval', $data['work_week']));
        sort($week);

        $entity->forceFill([
            'annual_leave_days' => $data['annual_leave_days'] ?? null,
            'leave_carry_over_days' => $data['leave_carry_over_days'] ?? 0,
            'notice_period_days' => $data['notice_period_days'] ?? null,
            'work_week' => $week === [1, 2, 3, 4, 5] ? null : $week,
        ]);
        if ($entity->isDirty()) {
            $changes = array_keys($entity->getDirty());
            $entity->save();
            Audit::log('people_policy_updated', $entity, ['entity_id' => $entity->id, 'fields' => $changes], log: 'people');
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('People policy saved.')]);

        return back();
    }

    public function storeHoliday(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $entity);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            // A range (e.g. Christmas to New Year): one holiday per day.
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
            'name' => ['required', 'string', 'max:255'],
            'recurring' => ['boolean'],
        ]);
        $from = CarbonImmutable::parse($data['date']);
        $to = filled($data['end_date'] ?? null) ? CarbonImmutable::parse((string) $data['end_date']) : $from;
        if ($from->diffInDays($to) >= 31) {
            throw ValidationException::withMessages(['end_date' => __('A holiday can last 31 days at most.')]);
        }

        DB::transaction(function () use ($entity, $from, $to, $data) {
            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                Holiday::query()->firstOrCreate(
                    ['entity_id' => $entity->id, 'date' => $day->toDateString(), 'name' => trim($data['name'])],
                    ['recurring' => (bool) ($data['recurring'] ?? false)],
                );
            }
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Holiday added.')]);

        return back();
    }

    /**
     * Holidays as shown: consecutive days with the same name are one row.
     *
     * @return list<array{ids: list<int>, from: string, to: string, name: string, recurring: bool}>
     */
    public static function grouped(Entity $entity, CarbonImmutable $since): array
    {
        $rows = Holiday::query()->where('entity_id', $entity->id)
            ->where(fn ($q) => $q->where('recurring', true)->orWhereDate('date', '>=', $since->toDateString()))
            ->orderBy('date')->get();

        $groups = [];
        foreach ($rows as $h) {
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['name'] === $h->name && $groups[$last]['recurring'] === $h->recurring
                && CarbonImmutable::parse($groups[$last]['to'])->addDay()->isSameDay($h->date)) {
                $groups[$last]['to'] = $h->date->toDateString();
                $groups[$last]['ids'][] = $h->id;

                continue;
            }
            $groups[] = ['ids' => [$h->id], 'from' => $h->date->toDateString(), 'to' => $h->date->toDateString(), 'name' => $h->name, 'recurring' => $h->recurring];
        }
        // Yearly ones first, by day of the year; then one-offs by date.
        usort($groups, fn (array $a, array $b) => [! $a['recurring'], $a['recurring'] ? substr($a['from'], 5) : $a['from']] <=> [! $b['recurring'], $b['recurring'] ? substr($b['from'], 5) : $b['from']]);

        return $groups;
    }

    public function destroyHoliday(Entity $entity, Holiday $holiday): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $entity);
        abort_unless($holiday->entity_id === $entity->id, 404);
        // The whole run it belongs to (e.g. every day of Christmas to New Year).
        $group = collect(self::grouped($entity, CarbonImmutable::create(1900)))->first(fn (array $g) => in_array($holiday->id, $g['ids'], true));
        Holiday::query()->whereIn('id', $group['ids'] ?? [$holiday->id])->get()->each->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Holiday deleted.')]);

        return back();
    }
}
