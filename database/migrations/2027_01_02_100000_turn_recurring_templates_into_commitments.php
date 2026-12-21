<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recurring templates become commitments: what we pay (or are paid) on
     * repeat, with how it is paid, how long a vendor waits, who looks after
     * it and when it renews. The rows stay (same ids and schedule) and go on
     * drafting transactions; new commitments don't unless asked to.
     */
    public function up(): void
    {
        Schema::create('payment_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('label', 80);
            // Never the full number.
            $table->string('last4', 4);
            // The last day the card works (end of its expiry month).
            $table->date('expires_on');
            $table->foreignId('money_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index('expires_on');
        });

        Schema::rename('recurring_templates', 'commitments');

        Schema::table('commitments', function (Blueprint $table) {
            // What the vendor charges in; may differ from the account's currency.
            $table->string('currency_code', 10)->nullable();
            // The usual range when the amount varies (usage-based services).
            $table->decimal('amount_min', 38, 18)->nullable();
            $table->decimal('amount_max', 38, 18)->nullable();
            // card | direct_debit | transfer | crypto; null = not set yet.
            $table->string('payment_method', 16)->nullable();
            $table->foreignId('payment_card_id')->nullable()->constrained()->restrictOnDelete();
            // Days after the due date before they block the service.
            $table->unsignedSmallInteger('grace_days')->default(3);
            $table->foreignId('counterparty_document_id')->nullable()->constrained()->nullOnDelete();
            $table->date('renews_on')->nullable();
            $table->unsignedSmallInteger('notice_days')->nullable();
            $table->boolean('auto_renew')->default(false);
            $table->boolean('creates_drafts')->default(false);
            $table->text('notes')->nullable();
        });

        Schema::create('commitment_user', function (Blueprint $table) {
            $table->foreignId('commitment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['commitment_id', 'user_id']);
        });

        // Converted ones keep drafting, in their account's currency, looked after by their author.
        DB::table('commitments')->update([
            'creates_drafts' => true,
            'currency_code' => DB::raw('(select currency_code from money_accounts where money_accounts.id = commitments.money_account_id)'),
        ]);
        DB::table('commitment_user')->insertUsing(
            ['commitment_id', 'user_id'],
            DB::table('commitments')->whereNotNull('created_by')->select(['id', 'created_by']),
        );
    }

    public function down(): void
    {
        // Templates always draft: pause the ones that didn't, or they would start to.
        DB::table('commitments')->where('creates_drafts', false)->update(['is_active' => false]);
        Schema::dropIfExists('commitment_user');
        Schema::table('commitments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_card_id');
            $table->dropConstrainedForeignId('counterparty_document_id');
            $table->dropColumn(['currency_code', 'amount_min', 'amount_max', 'payment_method', 'grace_days', 'renews_on', 'notice_days', 'auto_renew', 'creates_drafts', 'notes']);
        });
        Schema::rename('commitments', 'recurring_templates');
        Schema::dropIfExists('payment_cards');
    }
};
