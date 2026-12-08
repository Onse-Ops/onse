<?php

use App\Ledger\ChartOfAccounts;
use App\Models\Entity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Overpaid payroll transfers: the extra is owed back by the person
     * (1350, per-person sub-ledger) until refunds clear it.
     */
    public function up(): void
    {
        Schema::table('payroll_payments', function (Blueprint $table) {
            $table->decimal('overpaid', 38, 18)->nullable();
            $table->decimal('overpaid_functional', 38, 18)->nullable();
            $table->foreignId('overpaid_person_id')->nullable()->constrained('persons')->restrictOnDelete();
        });

        Schema::create('payroll_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('wallet_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->decimal('amount', 38, 18);
            $table->decimal('functional', 38, 18);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });

        // Without the audit line: the activity log gains its area/entity
        // columns only in a later migration (2026_12_16).
        activity()->withoutLogging(fn () => Entity::query()->each(
            fn (Entity $entity) => ChartOfAccounts::ensureFor($entity, ['1350']),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_refunds');
        Schema::table('payroll_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('overpaid_person_id');
            $table->dropColumn(['overpaid', 'overpaid_functional']);
        });
    }
};
