<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 4 (PRD §7): engagements, compensation, agreements and the
     * built-in simple electronic signature.
     */
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            // Encrypted JSON: {iban, bank_name, crypto_address, crypto_network}.
            $table->text('payout_details')->nullable();
            // A change the person asked for in the portal, awaiting HR.
            $table->text('payout_pending')->nullable();
            $table->timestamp('payout_pending_at')->nullable();
        });

        Schema::create('engagements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')->constrained('persons')->restrictOnDelete();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            // employment | contractor | advisor | director
            $table->string('type', 16);
            $table->string('title');
            $table->string('department')->nullable();
            $table->foreignId('manager_person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('probation_end')->nullable();
            // onboarding | active | notice | ended
            $table->string('status', 16)->default('active');
            $table->string('work_location')->nullable();
            $table->decimal('fte', 4, 2)->default(1);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['entity_id', 'status']);
        });

        Schema::create('compensations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('engagement_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 38, 18);
            $table->string('currency_code', 10);
            // monthly | annual | hourly | daily | per_deliverable
            $table->string('period', 16)->default('monthly');
            $table->boolean('is_gross')->default(true);
            // bank | crypto
            $table->string('payout_method', 16)->default('bank');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['engagement_id', 'effective_from']);
        });

        Schema::create('agreement_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 32);
            // HTML with {{merge.fields}}.
            $table->longText('body');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->foreignId('person_id')->constrained('persons')->restrictOnDelete();
            $table->foreignId('engagement_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('compensation_id')->nullable()->constrained('compensations')->nullOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('agreement_templates')->nullOnDelete();
            $table->string('type', 32);
            $table->string('title');
            $table->date('effective_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->boolean('auto_renew')->default(false);
            // draft | sent | partially_signed | signed | declined | void
            $table->string('status', 24)->default('draft');
            // Signers sign in order (true) or all at once.
            $table->boolean('sequential')->default(true);
            // The document as rendered from the template (frozen on send).
            $table->longText('body_html')->nullable();
            // The PDF everyone signs, and its fingerprint.
            $table->string('document_path')->nullable();
            $table->string('document_sha256', 64)->nullable();
            // Final artifact: signed document (generated) or certificate (uploaded docs).
            $table->string('signed_path')->nullable();
            $table->string('signed_sha256', 64)->nullable();
            $table->string('disk', 32)->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expiry_reminded_at')->nullable();
            $table->timestamps();

            $table->index(['entity_id', 'status']);
            $table->index('expiry_date');
        });

        Schema::create('agreement_signers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // employee | company
            $table->string('role', 16);
            $table->foreignId('person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email');
            // waiting | pending | signed | declined
            $table->string('status', 16)->default('waiting');
            // sha256 of the access token sent in the signing link.
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('otp_hash')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->unsignedTinyInteger('otp_attempts')->default(0);
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            // drawn | typed
            $table->string('signature_type', 8)->nullable();
            // PNG data URL (drawn) — small; kept in the row with the audit data.
            $table->longText('signature_image')->nullable();
            $table->string('typed_name')->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->text('declined_reason')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
        });

        // Append-only audit trail of the signing process.
        Schema::create('signature_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agreement_signer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 24);
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('document_sha256', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_events');
        Schema::dropIfExists('agreement_signers');
        Schema::dropIfExists('agreements');
        Schema::dropIfExists('agreement_templates');
        Schema::dropIfExists('compensations');
        Schema::dropIfExists('engagements');
        Schema::table('persons', function (Blueprint $table) {
            $table->dropColumn(['payout_details', 'payout_pending', 'payout_pending_at']);
        });
    }
};
