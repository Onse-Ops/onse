<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Compliance (KYC) files of officers and beneficial owners:
     * - a person's document may concern one company (source of funds for an
     *   investment in it) and carry a short description;
     * - expiry reminders for person documents, re-armed with a new date;
     * - document requests sent to a person from a company's Compliance tab;
     * - the HR system role gets compliance.view/manage, as new installs do.
     */
    public function up(): void
    {
        Schema::table('person_documents', function (Blueprint $table) {
            // Never hard-deleted while linked: DeleteEntity refuses.
            $table->foreignId('entity_id')->nullable()->after('person_id')->constrained()->restrictOnDelete();
            $table->text('description')->nullable()->after('expires_on');
            $table->timestamp('expiry_reminded_at')->nullable()->after('verified_by_id');
            $table->index(['entity_id', 'person_id']);
        });

        Schema::create('compliance_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->foreignId('person_id')->constrained('persons')->cascadeOnDelete();
            // Requirement keys (ComplianceRequirement) missing when asked.
            $table->json('requirements');
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['entity_id', 'person_id', 'created_at']);
        });

        $hr = DB::table('roles')->where('name', 'hr')->where('is_system', true)->value('id');
        if ($hr !== null) {
            foreach (['compliance.view', 'compliance.manage'] as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $hr, 'permission' => $permission]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', ['compliance.view', 'compliance.manage'])->delete();
        Schema::dropIfExists('compliance_requests');
        Schema::table('person_documents', function (Blueprint $table) {
            $table->dropIndex(['entity_id', 'person_id']);
            $table->dropConstrainedForeignId('entity_id');
            $table->dropColumn(['description', 'expiry_reminded_at']);
        });
    }
};
