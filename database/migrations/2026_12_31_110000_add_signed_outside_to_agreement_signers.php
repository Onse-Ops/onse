<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A signer who already signed the uploaded PDF elsewhere (the other side
     * of a form, a director on paper): recorded as signed outside Onse when
     * the agreement is sent, never invited. Such a signer needs no email.
     */
    public function up(): void
    {
        Schema::table('agreement_signers', function (Blueprint $table) {
            $table->boolean('signed_outside')->default(false)->after('email');
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        // A signer recorded without an address would block NOT NULL.
        DB::table('agreement_signers')->whereNull('email')->update(['email' => '']);
        Schema::table('agreement_signers', function (Blueprint $table) {
            $table->dropColumn('signed_outside');
            $table->string('email')->nullable(false)->change();
        });
    }
};
