<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Posting rules: what a form asks and which lines it books. The content
     * is versioned: an entry keeps the version it was booked with (its meta).
     */
    public function up(): void
    {
        Schema::create('posting_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('description', 1000)->nullable();
            $table->boolean('is_active')->default(true);
            // Entries above this total need a second person (0 = always, null = never).
            $table->decimal('approval_limit', 38, 18)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entity_id', 'name']);
        });

        Schema::create('posting_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('posting_rule_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('definition');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['posting_rule_id', 'version']);
        });

        // People without finance access who may fill the form in; finance reviews it.
        Schema::create('posting_rule_user', function (Blueprint $table) {
            $table->foreignId('posting_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['posting_rule_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_rule_user');
        Schema::dropIfExists('posting_rule_versions');
        Schema::dropIfExists('posting_rules');
    }
};
