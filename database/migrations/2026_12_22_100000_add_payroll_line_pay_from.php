<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The account the finance team plans to pay each line from (payout plan). */
    public function up(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->foreignId('pay_from_account_id')->nullable()->constrained('money_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pay_from_account_id');
        });
    }
};
