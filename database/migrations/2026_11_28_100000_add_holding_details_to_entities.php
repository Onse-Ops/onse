<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 1: full legal-entity details (PRD §4.1).
     */
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->string('legal_form', 64)->nullable()->after('legal_name');
            $table->string('registration_number', 64)->nullable();
            $table->string('tax_id', 64)->nullable();
            $table->string('vat_id', 64)->nullable();
            $table->text('address')->nullable();
            $table->date('incorporation_date')->nullable();
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
            $table->string('website')->nullable();
            $table->string('email')->nullable();
            $table->string('logo_path')->nullable();
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn([
                'legal_form', 'registration_number', 'tax_id', 'vat_id', 'address', 'incorporation_date',
                'fiscal_year_start_month', 'website', 'email', 'logo_path', 'notes',
            ]);
        });
    }
};
