<?php

namespace App\Audit;

use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * One line of the activity log. Besides Spatie's columns it carries the
 * area, entity and request it belongs to (filled by AuditTagger before
 * saving) and links to the people it concerns (activity_log_people).
 *
 * The log is append-only: on Postgres a trigger refuses updates/deletes.
 *
 * @property string|null $area
 * @property int|null $entity_id
 * @property string|null $request_id
 * @property string|null $via
 * @property string|null $subject_label
 */
class ActivityRecord extends Activity
{
    /** @var array<int, bool> person id => may read details; written after insert */
    public array $pendingPeople = [];

    protected static function booted(): void
    {
        static::created(function (ActivityRecord $activity) {
            if ($activity->pendingPeople === []) {
                return;
            }
            DB::table('activity_log_people')->insert(array_map(
                fn (int $personId, bool $own) => ['activity_id' => $activity->id, 'person_id' => $personId, 'own' => $own],
                array_keys($activity->pendingPeople),
                array_values($activity->pendingPeople),
            ));
            $activity->pendingPeople = [];
        });
    }
}
