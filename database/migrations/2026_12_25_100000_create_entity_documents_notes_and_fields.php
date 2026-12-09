<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company records: documents (files encrypted at rest), a note log that
 * replaces the single `entities.notes` text, and custom fields defined in
 * Settings with their values on each entity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entity_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('title', 160)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            // Set when the expiry reminder went out; cleared when the date changes.
            $table->timestamp('expiry_reminded_at')->nullable();
            $table->timestamps();
            $table->index(['entity_id', 'type']);
        });

        Schema::create('entity_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['entity_id', 'created_at']);
        });

        Schema::create('entity_fields', function (Blueprint $table) {
            $table->id();
            $table->string('label', 80);
            $table->string('type', 16);
            $table->json('options')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        // Values keyed by entity_fields.id; a deleted field's value is ignored.
        Schema::table('entities', function (Blueprint $table) {
            $table->json('custom_fields')->nullable();
        });

        // The old single note becomes the first line of the log.
        $now = now();
        DB::table('entities')->whereNotNull('notes')->where('notes', '<>', '')->orderBy('id')
            ->each(function (object $entity) use ($now) {
                DB::table('entity_notes')->insert([
                    'entity_id' => $entity->id,
                    'author_id' => null,
                    'body' => $entity->notes,
                    'created_at' => $entity->updated_at ?? $now,
                    'updated_at' => $entity->updated_at ?? $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn('custom_fields');
        });
        Schema::dropIfExists('entity_fields');
        Schema::dropIfExists('entity_notes');
        Schema::dropIfExists('entity_documents');
    }
};
