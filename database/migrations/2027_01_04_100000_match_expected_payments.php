<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an expected payment turned out to be: the bank line or transfer
     * that paid it, the transaction recorded for it, or the invoice it comes
     * as. A line pays one payment only.
     */
    public function up(): void
    {
        Schema::table('expected_payments', function (Blueprint $table) {
            $table->foreignId('bank_import_row_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('wallet_transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            // Undone by a person: never confirmed by itself again.
            $table->boolean('manual_only')->default(false);
        });

        // Converted templates drafted because nothing else booked them. Where bank
        // lines or a synced wallet bring the payment, the match does it now; accounts
        // without any data keep their drafts.
        DB::table('commitments')->where('creates_drafts', true)
            ->where(fn ($q) => $q
                ->whereExists(fn ($r) => $r->from('bank_import_rows')->whereColumn('bank_import_rows.money_account_id', 'commitments.money_account_id')
                    ->where('bank_import_rows.date', '>=', now()->subDays(90)->toDateString()))
                ->orWhereExists(fn ($r) => $r->from('wallet_tokens')->join('wallets', 'wallets.id', '=', 'wallet_tokens.wallet_id')
                    ->where('wallets.is_active', true)->whereColumn('wallet_tokens.money_account_id', 'commitments.money_account_id')))
            ->update(['creates_drafts' => false]);
    }

    public function down(): void
    {
        Schema::table('expected_payments', function (Blueprint $table) {
            // SQLite won't drop a column its index still names.
            foreach (['bank_import_row_id', 'wallet_transaction_id', 'invoice_id'] as $column) {
                $table->dropForeign([$column]);
                $table->dropUnique([$column]);
                $table->dropColumn($column);
            }
            $table->dropConstrainedForeignId('journal_entry_id');
            $table->dropColumn('manual_only');
        });
    }
};
