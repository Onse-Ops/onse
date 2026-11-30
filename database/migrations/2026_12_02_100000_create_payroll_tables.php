<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 5 (PRD §7.5): payroll runs → accrual and payment entries.
     */
    public function up(): void
    {
        // Payroll posts employer taxes and withholdings by system key.
        DB::table('gl_accounts')->where('code', '2300')->whereNull('system_key')->whereNull('counterpart_entity_id')->update(['system_key' => 'taxes_payable']);
        DB::table('gl_accounts')->where('code', '6200')->whereNull('system_key')->whereNull('counterpart_entity_id')->update(['system_key' => 'employer_tax_expense']);

        // Per-person sub-ledger for salaries payable (and any other line).
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignId('person_id')->nullable()->after('counterparty_id')->constrained('persons')->restrictOnDelete();
            $table->index('person_id');
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->date('period'); // first day of the month
            $table->string('status', 16)->default('draft'); // draft | submitted | approved | paid
            $table->foreignId('accrual_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'period']);
        });

        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('persons')->restrictOnDelete();
            $table->foreignId('engagement_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('compensation_id')->nullable()->constrained('compensations')->nullOnDelete();
            $table->string('kind', 16); // salary | contractor
            $table->string('currency_code', 10);
            $table->decimal('computed_base', 38, 18)->default(0);
            $table->decimal('base', 38, 18)->default(0);
            $table->boolean('base_overridden')->default(false);
            $table->decimal('bonus', 38, 18)->default(0);
            $table->decimal('allowance', 38, 18)->default(0);
            $table->decimal('deduction', 38, 18)->default(0);
            $table->decimal('employer_tax', 38, 18)->default(0);
            $table->string('payout_method', 16)->default('bank');
            $table->text('note')->nullable();
            $table->text('calculation')->nullable(); // how the base was drafted
            $table->string('invoice_path')->nullable();
            $table->string('invoice_name')->nullable();
            $table->decimal('accrual_rate', 38, 18)->nullable(); // set when the run is approved
            $table->timestamps();

            $table->unique(['payroll_run_id', 'engagement_id', 'currency_code']);
            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('payroll_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('wallet_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('reference')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_payment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_line_id')->constrained()->restrictOnDelete();
            $table->decimal('paid', 38, 18);    // in the money account's currency
            $table->decimal('settled', 38, 18); // in the line's currency
            $table->decimal('functional', 38, 18); // payable cleared, functional currency
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payment_items');
        Schema::dropIfExists('payroll_payments');
        Schema::dropIfExists('payroll_lines');
        Schema::dropIfExists('payroll_runs');
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('person_id');
        });
    }
};
