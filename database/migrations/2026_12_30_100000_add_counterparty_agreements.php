<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An agreement is with a person or with a counterparty (a vendor or
     * customer company), never both. Once signed, a counterparty contract is
     * filed in the counterparty's documents, linked back to its agreement.
     */
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->foreignId('person_id')->nullable()->change();
            $table->foreignId('counterparty_id')->nullable()->after('person_id')->constrained()->restrictOnDelete();
        });

        Schema::table('counterparty_documents', function (Blueprint $table) {
            $table->foreignId('agreement_id')->nullable()->after('entity_id')->constrained()->nullOnDelete();
            // Filed copies of an agreement (the contract, and for an uploaded
            // one its signature certificate); fileAgreement is idempotent.
            $table->index('agreement_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE agreements ADD CONSTRAINT agreements_one_party CHECK (num_nonnulls(person_id, counterparty_id) = 1)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE agreements DROP CONSTRAINT IF EXISTS agreements_one_party');
        }

        Schema::table('counterparty_documents', function (Blueprint $table) {
            $table->dropIndex(['agreement_id']);
            $table->dropConstrainedForeignId('agreement_id');
        });

        Schema::table('agreements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('counterparty_id');
            $table->foreignId('person_id')->nullable(false)->change();
        });
    }
};
