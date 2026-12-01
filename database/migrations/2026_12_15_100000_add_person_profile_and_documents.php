<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Self-service profile (tax residency, emergency contact) and identity
     * documents: scans are stored encrypted on the documents disk, the
     * document number is an encrypted column.
     */
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->string('tax_residency', 2)->nullable();
            $table->text('emergency_contact')->nullable();
            $table->timestamp('profile_completed_at')->nullable();
        });

        Schema::create('person_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')->constrained('persons')->cascadeOnDelete();
            $table->string('type', 32);
            $table->text('number')->nullable();
            $table->string('country', 2)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['person_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_documents');
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn(['tax_residency', 'emergency_contact', 'profile_completed_at']));
    }
};
