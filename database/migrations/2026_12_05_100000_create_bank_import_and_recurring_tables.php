<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 7 (PRD §5.4): CSV bank statement import → inbox, and recurring
     * templates that draft entries on schedule.
     */
    public function up(): void
    {
        Schema::create('bank_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->string('file_name');
            $table->json('mapping');
            $table->unsignedInteger('rows_count')->default(0);
            $table->unsignedInteger('duplicates_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bank_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_import_id')->constrained()->cascadeOnDelete();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->decimal('amount', 38, 18); // signed: + in, − out (account currency)
            $table->string('description', 500)->nullable();
            $table->string('reference')->nullable();
            $table->string('counterparty_name')->nullable();
            $table->string('status', 16)->default('pending'); // pending | booked | ignored | duplicate
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('created_entry')->default(false); // the inbox created the entry (vs linked)
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['money_account_id', 'status']);
            $table->index(['money_account_id', 'date']);
        });

        Schema::create('recurring_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('type', 16); // expense | income
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->constrained('gl_accounts')->restrictOnDelete();
            $table->foreignId('counterparty_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 38, 18);
            $table->string('description');
            $table->unsignedSmallInteger('every_months')->default(1); // 1 monthly, 3 quarterly, 12 yearly
            $table->date('next_date');
            $table->date('end_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('last_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_templates');
        Schema::dropIfExists('bank_import_rows');
        Schema::dropIfExists('bank_imports');
    }
};
