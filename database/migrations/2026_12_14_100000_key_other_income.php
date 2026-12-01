<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The engine books small unexpected receipts to 4900 Other income: find it by key. */
    public function up(): void
    {
        DB::table('gl_accounts')->where('code', '4900')->whereNull('system_key')->whereNull('counterpart_entity_id')
            ->update(['system_key' => 'other_income']);
    }

    public function down(): void
    {
        DB::table('gl_accounts')->where('system_key', 'other_income')->update(['system_key' => null]);
    }
};
