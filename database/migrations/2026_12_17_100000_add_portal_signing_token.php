<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A second signing link issued from the portal to a signed-in signer,
     * so the emailed link keeps working too. Spent together with it.
     */
    public function up(): void
    {
        Schema::table('agreement_signers', function (Blueprint $table) {
            $table->string('portal_token_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('agreement_signers', fn (Blueprint $table) => $table->dropColumn('portal_token_hash'));
    }
};
