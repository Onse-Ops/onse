<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A posted entry's description may be corrected (nothing else of it):
     * every change keeps the former text here, append-only. On Postgres the
     * ledger guards let a posted entry (and its lines) change their
     * description only, and only in the transaction that wrote the matching
     * history row, so even raw SQL cannot rewrite one silently.
     */
    public function up(): void
    {
        Schema::create('journal_entry_description_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->string('old_description', 500);
            $table->string('new_description', 500);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['journal_entry_id', 'id']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE journal_entry_description_changes ADD COLUMN txid bigint NOT NULL DEFAULT txid_current()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION journal_entry_description_changes_guard() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'journal_entry_description_changes is append-only';
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER journal_entry_description_changes_append_only BEFORE UPDATE OR DELETE ON journal_entry_description_changes
                FOR EACH ROW EXECUTE FUNCTION journal_entry_description_changes_guard();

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
                    IF (to_jsonb(NEW) - 'description' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'description' - 'updated_at') THEN
                        RAISE EXCEPTION 'posted journal entry % is immutable', OLD.id;
                    END IF;
                    IF NEW.description IS DISTINCT FROM OLD.description AND NOT EXISTS (
                        SELECT 1 FROM journal_entry_description_changes h
                         WHERE h.journal_entry_id = NEW.id AND h.old_description = OLD.description
                           AND h.new_description = NEW.description AND h.txid = txid_current()
                    ) THEN
                        RAISE EXCEPTION 'posted journal entry % changes its description only with a history row', OLD.id;
                    END IF;
                    RETURN NEW;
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

            CREATE OR REPLACE FUNCTION journal_lines_guard() RETURNS trigger AS $$
            DECLARE s text;
            BEGIN
                SELECT status INTO s FROM journal_entries
                 WHERE id = (CASE WHEN TG_OP = 'DELETE' THEN OLD.journal_entry_id ELSE NEW.journal_entry_id END);
                IF s = 'posted' THEN
                    IF TG_OP <> 'UPDATE' THEN
                        RAISE EXCEPTION 'lines of a posted journal entry are immutable';
                    END IF;
                    -- Only a description, alongside its entry's history row.
                    IF (to_jsonb(NEW) - 'description' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'description' - 'updated_at')
                       OR NOT EXISTS (
                           SELECT 1 FROM journal_entry_description_changes h
                            WHERE h.journal_entry_id = NEW.journal_entry_id AND h.txid = txid_current()
                       ) THEN
                        RAISE EXCEPTION 'lines of a posted journal entry are immutable';
                    END IF;
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Back to "posted = untouchable".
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

                DROP TRIGGER IF EXISTS journal_entry_description_changes_append_only ON journal_entry_description_changes;
                DROP FUNCTION IF EXISTS journal_entry_description_changes_guard();
            SQL);
        }

        Schema::dropIfExists('journal_entry_description_changes');
    }
};
