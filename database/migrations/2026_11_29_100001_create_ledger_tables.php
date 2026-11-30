<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Double-entry core (PRD §5). Amounts are numeric(38,18): token amounts
     * need 18 decimals; functional amounts are rounded to their currency.
     */
    public function up(): void
    {
        Schema::create('gl_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $table->string('code', 32);
            $table->string('name');
            // asset | liability | equity | revenue | expense
            $table->string('type', 16);
            // Restrict postings to one currency (money accounts), else null.
            $table->string('currency_code', 10)->nullable();
            // Accounts the engine relies on: opening_balance, fx_gain_loss,
            // suspense, ic_receivable, ic_payable, … (null for normal accounts).
            $table->string('system_key', 32)->nullable();
            $table->foreignId('counterpart_entity_id')->nullable()->constrained('entities')->restrictOnDelete();
            // Intercompany revenue/expense: eliminated in consolidation.
            $table->boolean('is_intercompany')->default(false);
            $table->boolean('is_postable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'code']);
            $table->index(['entity_id', 'system_key', 'counterpart_entity_id']);
            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('counterparties', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // vendor | customer | both | other
            $table->string('kind', 16)->default('vendor');
            $table->string('tax_id', 64)->nullable();
            $table->char('country', 2)->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index('name');
        });

        Schema::create('money_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gl_account_id')->unique()->constrained('gl_accounts')->restrictOnDelete();
            $table->string('name');
            // bank | cash | card | crypto_wallet | payment_provider | personal
            $table->string('type', 24);
            $table->string('currency_code', 10);
            $table->string('institution')->nullable();
            // IBAN, card last digits, wallet address…
            $table->string('identifier')->nullable();
            // personal accounts: whose money it is (company owes them)
            $table->foreignId('person_id')->nullable()->constrained('persons')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            // Assigned on posting: CODE-YYYY-000001, unique per entity.
            $table->string('number', 48)->nullable();
            $table->date('date');
            $table->string('description', 500);
            // draft | posted
            $table->string('status', 16)->default('draft');
            // expense | income | transfer | intercompany | manual | opening_balance | reversal
            $table->string('type', 24);
            // Links the two entries of one intercompany operation.
            $table->uuid('group_uuid')->nullable()->index();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            // The operational form input, so a draft re-opens in its form.
            $table->json('meta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'number']);
            $table->index(['entity_id', 'status', 'date']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('gl_account_id')->constrained('gl_accounts')->restrictOnDelete();
            // Functional-currency amounts (exactly one side is non-zero).
            $table->decimal('debit', 38, 18)->default(0);
            $table->decimal('credit', 38, 18)->default(0);
            // Transaction currency, unsigned amount, and rate to functional.
            $table->string('currency_code', 10);
            $table->decimal('amount', 38, 18);
            $table->decimal('rate', 38, 18);
            $table->foreignId('counterparty_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 500)->nullable();
            $table->timestamps();

            $table->index('gl_account_id');
            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('journal_sequences', function (Blueprint $table) {
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->primary(['entity_id', 'year']);
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            // First day of the month.
            $table->date('month');
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entity_id', 'month']);
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->morphs('attachable');
            $table->string('disk', 32);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            $this->postgresGuards();
        }
    }

    /**
     * Defence in depth: the database itself refuses unbalanced or edited
     * posted entries, whatever code path tries.
     */
    private function postgresGuards(): void
    {
        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_status CHECK (status IN ('draft', 'posted'))");
        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_posted_numbered CHECK (status <> 'posted' OR (number IS NOT NULL AND posted_at IS NOT NULL))");
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_one_side CHECK (debit >= 0 AND credit >= 0 AND (debit = 0) <> (credit = 0))');
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_amount CHECK (amount > 0 AND rate > 0)');

        // Posted entries are immutable; posting requires balanced lines.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION journal_entries_guard() RETURNS trigger AS $$
            DECLARE d numeric; c numeric; n integer;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status = 'posted' THEN
                        RAISE EXCEPTION 'posted journal entry % cannot be deleted', OLD.id;
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.status = 'posted' THEN
                    RAISE EXCEPTION 'posted journal entry % is immutable', OLD.id;
                END IF;
                IF NEW.status = 'posted' THEN
                    SELECT coalesce(sum(debit), 0), coalesce(sum(credit), 0), count(*)
                      INTO d, c, n FROM journal_lines WHERE journal_entry_id = NEW.id;
                    IF n < 2 OR d <> c OR d = 0 THEN
                        RAISE EXCEPTION 'journal entry % is not balanced (debit %, credit %, % lines)', NEW.id, d, c, n;
                    END IF;
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;

            CREATE TRIGGER journal_entries_guard BEFORE UPDATE OR DELETE ON journal_entries
                FOR EACH ROW EXECUTE FUNCTION journal_entries_guard();

            CREATE OR REPLACE FUNCTION journal_lines_guard() RETURNS trigger AS $$
            DECLARE s text;
            BEGIN
                SELECT status INTO s FROM journal_entries
                 WHERE id = (CASE WHEN TG_OP = 'DELETE' THEN OLD.journal_entry_id ELSE NEW.journal_entry_id END);
                IF s = 'posted' THEN
                    RAISE EXCEPTION 'lines of a posted journal entry are immutable';
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;

            CREATE TRIGGER journal_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON journal_lines
                FOR EACH ROW EXECUTE FUNCTION journal_lines_guard();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS journal_lines_guard ON journal_lines; DROP FUNCTION IF EXISTS journal_lines_guard();');
            DB::unprepared('DROP TRIGGER IF EXISTS journal_entries_guard ON journal_entries; DROP FUNCTION IF EXISTS journal_entries_guard();');
        }

        Schema::dropIfExists('attachments');
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('journal_sequences');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('money_accounts');
        Schema::dropIfExists('counterparties');
        Schema::dropIfExists('gl_accounts');
    }
};
