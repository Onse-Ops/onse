<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Role-based access control.
     *
     * Permissions are a code-defined catalogue (App\Enums\Permission), so only
     * the role → permission grants live in the database. A role assignment is
     * either global (entity_id NULL) or scoped to one legal entity.
     */
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('label');
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 64);
            $table->primary(['role_id', 'permission']);
        });

        Schema::create('role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->nullable()->constrained()->cascadeOnDelete();
            // manual = granted in the app; sso = derived from Authentik groups
            // and replaced on every SSO login.
            $table->string('source', 16)->default('manual');
            $table->timestamps();

            $table->index(['user_id', 'source']);
        });

        Schema::create('sso_group_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('group');
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->index('group');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_group_mappings');
        Schema::dropIfExists('role_assignments');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('roles');
    }
};
