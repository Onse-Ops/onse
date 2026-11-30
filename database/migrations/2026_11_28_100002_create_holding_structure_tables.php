<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who owns what share of an entity, over time. The owner is exactly
        // one of: another entity, or a person.
        Schema::create('entity_ownerships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_entity_id')->nullable()->constrained('entities')->restrictOnDelete();
            $table->foreignId('owner_person_id')->nullable()->constrained('persons')->restrictOnDelete();
            // 0.0001–100.0000 %
            $table->decimal('percentage', 7, 4);
            $table->string('share_class', 64)->nullable();
            $table->unsignedBigInteger('shares')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['entity_id', 'effective_from']);
        });

        // Directors, signatories and other officers of an entity, over time.
        Schema::create('entity_officers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('persons')->restrictOnDelete();
            $table->string('role', 32);
            $table->string('title')->nullable();
            $table->boolean('can_sign')->default(false);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['entity_id', 'effective_to']);
        });

        Schema::create('entity_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('color', 16)->default('slate');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('entity_group_entity', function (Blueprint $table) {
            $table->foreignId('entity_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->primary(['entity_group_id', 'entity_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE entity_ownerships ADD CONSTRAINT entity_ownerships_one_owner CHECK ((owner_entity_id IS NULL) <> (owner_person_id IS NULL))');
            DB::statement('ALTER TABLE entity_ownerships ADD CONSTRAINT entity_ownerships_not_self CHECK (owner_entity_id IS NULL OR owner_entity_id <> entity_id)');
            DB::statement('ALTER TABLE entity_ownerships ADD CONSTRAINT entity_ownerships_percentage CHECK (percentage > 0 AND percentage <= 100)');
            DB::statement('ALTER TABLE entity_ownerships ADD CONSTRAINT entity_ownerships_period CHECK (effective_to IS NULL OR effective_to >= effective_from)');
            DB::statement('ALTER TABLE entity_officers ADD CONSTRAINT entity_officers_period CHECK (effective_to IS NULL OR effective_to >= effective_from)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_group_entity');
        Schema::dropIfExists('entity_groups');
        Schema::dropIfExists('entity_officers');
        Schema::dropIfExists('entity_ownerships');
    }
};
