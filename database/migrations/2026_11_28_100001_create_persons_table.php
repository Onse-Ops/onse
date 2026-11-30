<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Natural persons: shareholders, directors, signatories — and, from Phase
     * 4, employees and contractors. Optionally linked to a login (users).
     * Personal identifiers are encrypted at rest (see Person casts).
     */
    public function up(): void
    {
        Schema::create('persons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('legal_name');
            $table->string('preferred_name')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('phone', 64)->nullable();
            $table->char('citizenship', 2)->nullable();
            // Encrypted columns are text: ciphertext is much longer than the value.
            $table->text('date_of_birth')->nullable();
            $table->text('tax_id')->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();

            $table->index('legal_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('persons');
    }
};
