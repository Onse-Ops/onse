<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A transfer a person sent back to the inbox (Reopen, or reversing its
     * entry) is theirs to book: wallet rules and the own-wallet matcher skip
     * it, or the next sync would book it the same way again.
     */
    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->boolean('manual_only')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->dropColumn('manual_only');
        });
    }
};
