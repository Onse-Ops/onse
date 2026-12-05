<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The account payroll suggests first: one bank account per currency and
     * one wallet per network, per company (kept unique by PaymentMethods).
     */
    public function up(): void
    {
        Schema::table('money_accounts', function (Blueprint $table) {
            $table->boolean('payroll_default')->default(false);
        });
        Schema::table('wallets', function (Blueprint $table) {
            $table->boolean('payroll_default')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('money_accounts', fn (Blueprint $table) => $table->dropColumn('payroll_default'));
        Schema::table('wallets', fn (Blueprint $table) => $table->dropColumn('payroll_default'));
    }
};
