<?php

use App\Modules\Edition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Remember what this instance was installed as. Anything that existed
     * before editions did is a business; a new database (no roles yet, the
     * seeder runs after the migrations) is whatever ONSE_EDITION says.
     */
    public function up(): void
    {
        $edition = DB::table('roles')->exists() ? 'business' : Edition::current()->value;

        DB::table('settings')->insertOrIgnore(['key' => 'edition', 'value' => json_encode($edition), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'edition')->delete();
    }
};
