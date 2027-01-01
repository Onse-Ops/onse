<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Editing categories used to come with finance.journal_manual. Every role
     * that has it, system or custom, gets the new right too, so nobody loses
     * anything.
     */
    public function up(): void
    {
        DB::table('role_permissions')->insertUsing(
            ['role_id', 'permission'],
            DB::table('role_permissions as held')->where('held.permission', 'finance.journal_manual')
                ->whereNotExists(fn ($q) => $q->from('role_permissions as has')->whereColumn('has.role_id', 'held.role_id')->where('has.permission', 'finance.categories'))
                ->selectRaw("held.role_id, 'finance.categories'"),
        );
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'finance.categories')->delete();
    }
};
