<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** "Sync now" queues the sync; this marks it as running until the job ends. */
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->timestamp('sync_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('wallets', fn (Blueprint $table) => $table->dropColumn('sync_requested_at'));
    }
};
