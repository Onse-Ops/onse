<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** "Change in value" for companies that have their chart already (new ones get it from the template). */
    public function up(): void
    {
        $fx = DB::table('gl_accounts')->where('system_key', 'fx_gain_loss')->whereNull('counterpart_entity_id')->get(['entity_id', 'parent_id', 'pnl_line_id']);
        foreach ($fx as $row) {
            $codes = DB::table('gl_accounts')->where('entity_id', $row->entity_id)->pluck('code')->flip();
            if (DB::table('gl_accounts')->where('entity_id', $row->entity_id)->where('system_key', 'value_change')->exists()) {
                continue;
            }
            // 7600 may be an account they added themselves.
            $code = 7600;
            while ($codes->has((string) $code)) {
                $code++;
            }
            DB::table('gl_accounts')->insert([
                'entity_id' => $row->entity_id,
                'parent_id' => $row->parent_id,
                'code' => (string) $code,
                'name' => 'Change in value',
                'type' => 'expense',
                'system_key' => 'value_change',
                'is_intercompany' => false,
                'is_postable' => true,
                'is_active' => true,
                'pnl_line_id' => $row->pnl_line_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Keep it where something was booked: a posted entry can't lose its account.
        DB::table('gl_accounts')->where('system_key', 'value_change')
            ->whereNotIn('id', DB::table('journal_lines')->select('gl_account_id'))->delete();
    }
};
