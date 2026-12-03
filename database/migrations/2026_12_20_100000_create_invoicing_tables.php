<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Sales invoices, purchase bills, credit notes and their payments (docs/invoicing.md). */
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->string('invoice_prefix', 20)->nullable();
            $table->unsignedSmallInteger('invoice_due_days')->default(14);
            $table->text('invoice_footer')->nullable();
        });
        Schema::table('counterparties', function (Blueprint $table) {
            $table->text('address')->nullable();
        });

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('rate', 9, 4)->default(0);
            // standard | reduced | zero | exempt | out_of_scope | reverse_charge
            $table->string('kind', 20);
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['entity_id', 'is_active']);
        });

        Schema::create('invoice_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('series', 20); // sales | credit_note | purchase
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->unique(['entity_id', 'series', 'year']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // sales | purchase
            $table->string('type', 20)->default('invoice'); // invoice | credit_note
            $table->string('status', 20)->default('draft'); // draft | issued | paid | cancelled
            $table->string('number', 60)->nullable();
            $table->string('reference', 120)->nullable();
            $table->foreignId('counterparty_id')->nullable()->constrained()->restrictOnDelete();
            // Another company of the group (intercompany): no counterparty then.
            $table->foreignId('partner_entity_id')->nullable()->constrained('entities')->restrictOnDelete();
            $table->foreignId('credit_of_id')->nullable()->constrained('invoices')->restrictOnDelete();
            // The other side of an intercompany invoice (the buyer's bill).
            $table->foreignId('mirror_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('currency_code', 10);
            $table->date('issue_date');
            $table->date('due_date')->nullable();
            $table->date('supply_date')->nullable();
            $table->decimal('rate', 38, 18)->nullable(); // override: functional units per unit
            $table->decimal('subtotal', 38, 18)->default(0);
            $table->decimal('tax_total', 38, 18)->default(0);
            $table->decimal('total', 38, 18)->default(0);
            $table->decimal('paid_total', 38, 18)->default(0);
            $table->text('notes')->nullable();
            $table->json('parties')->nullable(); // seller/buyer snapshot at issue
            $table->json('payment_options')->nullable(); // {accounts: [ids], wallets: [ids]}
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['entity_id', 'number']);
            $table->index(['entity_id', 'kind', 'status']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->text('description');
            $table->decimal('quantity', 38, 18);
            $table->decimal('unit_price', 38, 18);
            $table->foreignId('gl_account_id')->constrained('gl_accounts')->restrictOnDelete();
            $table->foreignId('tax_rate_id')->nullable()->constrained()->nullOnDelete();
            // Snapshot of the rate at the time (the rate row may change later).
            $table->string('tax_name', 80)->nullable();
            $table->string('tax_kind', 20)->nullable();
            $table->decimal('tax_rate', 9, 4)->default(0);
            $table->decimal('net', 38, 18);
            $table->decimal('tax', 38, 18);
        });

        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->decimal('amount', 38, 18); // of the invoice settled
            $table->decimal('received', 38, 18); // in the money account's currency
            $table->decimal('cleared', 38, 18); // receivable/payable cleared, functional currency
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The engine finds receivables, payables and VAT by key.
        DB::table('gl_accounts')->where('code', '1300')->where('type', 'asset')->whereNull('system_key')->whereNull('counterpart_entity_id')->update(['system_key' => 'accounts_receivable']);
        DB::table('gl_accounts')->where('code', '2100')->where('type', 'liability')->whereNull('system_key')->whereNull('counterpart_entity_id')->update(['system_key' => 'accounts_payable']);
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payments');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('invoice_counters');
        Schema::dropIfExists('tax_rates');
        Schema::table('counterparties', fn (Blueprint $table) => $table->dropColumn('address'));
        Schema::table('entities', fn (Blueprint $table) => $table->dropColumn(['invoice_prefix', 'invoice_due_days', 'invoice_footer']));
        DB::table('gl_accounts')->whereIn('system_key', ['accounts_receivable', 'accounts_payable'])->update(['system_key' => null]);
    }
};
