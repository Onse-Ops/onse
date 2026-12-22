<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What people were already told about, so each warning goes out once. */
    public function up(): void
    {
        Schema::table('expected_payments', fn (Blueprint $t) => $t->timestamp('urgent_notified_at')->nullable());
        Schema::table('payment_cards', fn (Blueprint $t) => $t->timestamp('expiry_reminded_at')->nullable());
        Schema::table('commitments', fn (Blueprint $t) => $t->timestamp('renewal_reminded_at')->nullable());
        Schema::table('users', fn (Blueprint $t) => $t->date('payments_digest_on')->nullable());
    }

    public function down(): void
    {
        Schema::table('expected_payments', fn (Blueprint $t) => $t->dropColumn('urgent_notified_at'));
        Schema::table('payment_cards', fn (Blueprint $t) => $t->dropColumn('expiry_reminded_at'));
        Schema::table('commitments', fn (Blueprint $t) => $t->dropColumn('renewal_reminded_at'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('payments_digest_on'));
    }
};
