<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The system Finance role handles compliance files by default (as new
     * installs seed it). Admins can take it away in Settings → Roles.
     */
    public function up(): void
    {
        $finance = DB::table('roles')->where('name', 'finance')->where('is_system', true)->value('id');
        if ($finance === null) {
            return;
        }
        foreach (['compliance.view', 'compliance.manage'] as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $finance, 'permission' => $permission]);
        }
    }

    public function down(): void
    {
        $finance = DB::table('roles')->where('name', 'finance')->where('is_system', true)->value('id');
        if ($finance !== null) {
            DB::table('role_permissions')->where('role_id', $finance)->whereIn('permission', ['compliance.view', 'compliance.manage'])->delete();
        }
    }
};
