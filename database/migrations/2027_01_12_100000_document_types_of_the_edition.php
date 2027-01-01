<?php

use App\Modules\Edition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * An edition with document types of its own gets those instead of the ones
     * every instance started with. Only on a new database: an edition can't
     * change later, and one without its own types (business) is left alone.
     */
    public function up(): void
    {
        $types = Edition::current()->documentTypes();
        if ($types === null || DB::table('roles')->exists()) {
            return;
        }

        // "Not in use" holds for all of them: nothing was ever recorded here.
        DB::table('document_types')->delete();
        $now = now();
        DB::table('document_types')->insert(array_map(fn (string $key, array $areas) => [
            'key' => $key,
            'name' => null,
            'for_people' => in_array('people', $areas, true),
            'for_counterparties' => in_array('counterparties', $areas, true),
            'for_companies' => in_array('companies', $areas, true),
            'created_at' => $now,
            'updated_at' => $now,
        ], array_keys($types), array_values($types)));
    }

    public function down(): void
    {
        // The table goes with the migration that made it.
    }
};
