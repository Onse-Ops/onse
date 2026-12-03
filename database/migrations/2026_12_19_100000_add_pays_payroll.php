<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which bank accounts and wallets pay people: chosen, not every active
     * one. Existing active ones start ticked so nothing changes until the
     * finance team unticks the old ones.
     */
    public function up(): void
    {
        Schema::table('money_accounts', function (Blueprint $table) {
            $table->boolean('pays_payroll')->default(false);
        });
        Schema::table('wallets', function (Blueprint $table) {
            $table->boolean('pays_payroll')->default(false);
        });

        DB::table('money_accounts')->whereNull('archived_at')->whereIn('type', ['bank', 'payment_provider'])->update(['pays_payroll' => true]);
        DB::table('wallets')->where('is_active', true)->update(['pays_payroll' => true]);
    }

    public function down(): void
    {
        Schema::table('money_accounts', fn (Blueprint $table) => $table->dropColumn('pays_payroll'));
        Schema::table('wallets', fn (Blueprint $table) => $table->dropColumn('pays_payroll'));
    }
};
