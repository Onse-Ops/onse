<?php

namespace App\Audit;

use App\Enums\Permission;
use App\Models\Compensation;
use App\Models\Person;
use App\Models\User;
use App\People\PeopleAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Who may read which activity:
 *
 * - the owner and global auditors (audit.view): everything;
 * - a module's readers: that area, in the entities where they hold its
 *   permission (finance.view → finance, payroll.view → payroll,
 *   people.manage → people, entities.view → holding, equity.view → equity,
 *   budget.view → budgets); pay records also need compensation.view;
 * - everyone: what they did themselves and what concerns them (linked to
 *   their person record). For lines they see only because they are
 *   concerned, details are shown only when the line is about them (their
 *   record, contract, pay line…), never e.g. totals of a whole payroll.
 */
final class ActivityFeed
{
    /** Area => permission that opens it. Admin and auth need audit.view. */
    public const AREA_PERMISSION = [
        'finance' => Permission::FinanceView,
        'payroll' => Permission::PayrollView,
        'people' => Permission::PeopleManage,
        'compliance' => Permission::ComplianceView,
        'holding' => Permission::EntitiesView,
        'equity' => Permission::EquityView,
        'budgets' => Permission::BudgetView,
    ];

    /** Keys never shown to someone who only reads about themselves. */
    private const HR_ONLY_KEYS = ['notes', 'note'];

    public static function seesEverything(User $user): bool
    {
        return $user->access()->can(Permission::AuditView);
    }

    /** @return list<string> areas the user reads as a module reader */
    public static function areas(User $user): array
    {
        if (self::seesEverything($user)) {
            return AuditScope::AREAS;
        }

        return array_values(array_filter(array_keys(self::AREA_PERMISSION), fn (string $a) => $user->access()->canAnywhere(self::AREA_PERMISSION[$a])));
    }

    /**
     * @param  Builder<ActivityRecord>  $query
     */
    public static function scope(Builder $query, User $user): void
    {
        if (self::seesEverything($user)) {
            return;
        }

        $personId = $user->person?->id;
        $morph = (new User)->getMorphClass();

        $query->where(function (Builder $q) use ($user, $personId, $morph) {
            foreach (self::AREA_PERMISSION as $area => $permission) {
                $ids = $user->access()->entityIdsWith($permission);
                if ($ids === []) {
                    continue;
                }
                $q->orWhere(function (Builder $w) use ($area, $ids, $user) {
                    $w->where('area', $area);
                    if ($area === 'people') {
                        self::compensationGuard($w, $user);
                    }
                    if ($ids === null) {
                        return;
                    }
                    $w->where(function (Builder $e) use ($ids, $area, $user) {
                        $e->whereIn('entity_id', $ids);
                        // People and their documents belong to no entity:
                        // follow the people the reader manages.
                        if ($area === 'people') {
                            $e->orWhereExists(fn (QueryBuilder $p) => $p->from('activity_log_people')
                                ->whereColumn('activity_log_people.activity_id', 'activity_log.id')
                                ->whereIn('activity_log_people.person_id', Person::query()->visibleTo($user, Permission::PeopleManage)->select('persons.id')));
                        }
                    });
                });
            }

            // Their own doings and what concerns them.
            $q->orWhere(fn (Builder $w) => $w->where('causer_type', $morph)->where('causer_id', $user->id));
            $q->orWhere(fn (Builder $w) => $w->where('subject_type', $morph)->where('subject_id', $user->id));
            if ($personId !== null) {
                $q->orWhereExists(fn (QueryBuilder $p) => $p->from('activity_log_people')
                    ->whereColumn('activity_log_people.activity_id', 'activity_log.id')
                    ->where('activity_log_people.person_id', $personId));
            }
        });
    }

    /**
     * Pay records: only with compensation.view.
     *
     * @param  Builder<ActivityRecord>  $w
     */
    private static function compensationGuard(Builder $w, User $user): void
    {
        $ids = $user->access()->entityIdsWith(Permission::CompensationView);
        if ($ids === null) {
            return;
        }
        $type = (new Compensation)->getMorphClass();
        $w->where(fn (Builder $c) => $c->where('subject_type', '!=', $type)->orWhereNull('subject_type')
            ->when($ids !== [], fn (Builder $c) => $c->orWhereIn('entity_id', $ids)));
    }

    /**
     * Whether the user reads this line in full (changes and properties).
     *
     * @param  array<int, bool>  $people  person id => own
     */
    public static function readsFully(User $user, ActivityRecord $a, array $people): bool
    {
        if (self::seesEverything($user)) {
            return true;
        }
        $morph = (new User)->getMorphClass();
        if ($a->causer_type === $morph && (int) $a->causer_id === $user->id) {
            return true;
        }

        $permission = self::AREA_PERMISSION[$a->area ?? ''] ?? null;
        if ($permission !== null && ($a->subject_type !== (new Compensation)->getMorphClass() || $user->access()->can(Permission::CompensationView, $a->entity_id))) {
            if ($user->access()->can($permission, $a->entity_id)) {
                return true;
            }
            if ($a->area === 'people' && $people !== []) {
                foreach (Person::query()->whereKey(array_keys($people))->get() as $person) {
                    if (PeopleAccess::can($user, $person, Permission::PeopleManage)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Details for someone reading about themselves: own lines, minus HR notes.
     *
     * @param  array<int, bool>  $people
     */
    public static function ownDetail(User $user, array $people): bool
    {
        $personId = $user->person?->id;

        return $personId !== null && ($people[$personId] ?? false);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutHrNotes(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, self::HR_ONLY_KEYS, true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::withoutHrNotes($value);
            }
        }

        return $data;
    }

    /**
     * People linked to each activity.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array<int, bool>> activity id => [person id => own]
     */
    public static function people(array $ids): array
    {
        $out = [];
        foreach (DB::table('activity_log_people')->whereIn('activity_id', $ids)->get() as $row) {
            $out[(int) $row->activity_id][(int) $row->person_id] = (bool) $row->own;
        }

        return $out;
    }
}
