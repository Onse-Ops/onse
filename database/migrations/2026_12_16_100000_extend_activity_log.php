<?php

use App\Audit\ActivityRecord;
use App\Audit\AuditTagger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The activity log becomes the full audit trail: each line knows its
     * area, entity, request and channel, and which people it concerns.
     * Existing lines are classified once; on Postgres the table is then
     * made append-only.
     */
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->string('area', 16)->nullable()->index();
            $table->foreignId('entity_id')->nullable()->index();
            $table->uuid('request_id')->nullable()->index();
            $table->string('via', 16)->nullable();
            $table->string('subject_label', 200)->nullable();
            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });

        Schema::create('activity_log_people', function (Blueprint $table) {
            $table->foreignId('activity_id')->constrained('activity_log')->cascadeOnDelete();
            // No foreign key: the trail outlives a deleted person record.
            $table->unsignedBigInteger('person_id');
            $table->boolean('own')->default(false);
            $table->primary(['activity_id', 'person_id']);
            $table->index('person_id');
        });

        $this->backfill();

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION activity_log_guard() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'activity_log is append-only';
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER activity_log_append_only BEFORE UPDATE OR DELETE ON activity_log
                    FOR EACH ROW EXECUTE FUNCTION activity_log_guard();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS activity_log_append_only ON activity_log; DROP FUNCTION IF EXISTS activity_log_guard();');
        }
        Schema::dropIfExists('activity_log_people');
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropIndex(['created_at']);
            $table->dropColumn(['area', 'entity_id', 'request_id', 'via', 'subject_label']);
        });
    }

    private function backfill(): void
    {
        $tagger = new AuditTagger;
        ActivityRecord::query()->with('subject')->orderBy('id')->chunkById(500, function ($rows) use ($tagger) {
            foreach ($rows as $activity) {
                /** @var ActivityRecord $activity */
                $activity->via = 'web';
                try {
                    $tagger->tag($activity);
                } catch (Throwable) {
                    continue;
                }
                DB::table('activity_log')->where('id', $activity->id)->update([
                    'area' => $activity->area, 'entity_id' => $activity->entity_id, 'via' => $activity->causer_id ? 'web' : 'system',
                    'subject_label' => $activity->subject_label,
                ]);
                foreach ($activity->pendingPeople as $personId => $own) {
                    DB::table('activity_log_people')->insertOrIgnore(['activity_id' => $activity->id, 'person_id' => $personId, 'own' => $own]);
                }
            }
        });
    }
};
