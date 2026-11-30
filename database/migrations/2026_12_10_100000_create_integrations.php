<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * External services that push data over the REST API (/api/v1). Each
     * integration acts through its own service user (users.kind =
     * integration) that cannot sign in; its permissions come from the
     * integration's abilities and entity scope, not from roles.
     * api_receipts remember each item's external_id, so a resend is not
     * booked twice.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('kind', 16)->default('person')->index();
        });

        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->string('name');
            $table->json('abilities');
            $table->json('entity_ids')->nullable(); // NULL = all entities
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32); // bank_line | transaction
            $table->string('external_id', 191);
            $table->string('subject_type', 32);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['integration_id', 'kind', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_receipts');
        Schema::dropIfExists('integrations');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn('kind');
        });
    }
};
