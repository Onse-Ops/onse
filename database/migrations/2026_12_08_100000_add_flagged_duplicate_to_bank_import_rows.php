<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remember that a row was flagged as a possible duplicate at import, so it
     * never counts as a known copy later (after being ignored or reopened).
     */
    public function up(): void
    {
        Schema::table('bank_import_rows', function (Blueprint $table) {
            $table->boolean('flagged_duplicate')->default(false);
        });
        DB::table('bank_import_rows')->where('status', 'duplicate')->update(['flagged_duplicate' => true]);
    }

    public function down(): void
    {
        Schema::table('bank_import_rows', function (Blueprint $table) {
            $table->dropColumn('flagged_duplicate');
        });
    }
};
