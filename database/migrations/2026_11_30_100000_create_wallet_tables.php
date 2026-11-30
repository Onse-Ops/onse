<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Read-only crypto wallet tracking (PRD §6).
     */
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            // Key of config('crypto.chains').
            $table->string('chain', 32);
            // EVM: lowercase 0x…; TRON: base58 T….
            $table->string('address', 64);
            $table->string('label');
            // self | exchange | multisig
            $table->string('custodian', 16)->default('self');
            // Transfers before this day are not imported (opening balance covers them).
            $table->date('sync_from');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_sync_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['chain', 'address']);
        });

        // One per tracked asset of a wallet; each books into its own money account.
        Schema::create('wallet_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained()->cascadeOnDelete();
            // Config key: 'native' or a token symbol (USDT…).
            $table->string('token', 16);
            $table->string('contract_address', 64)->nullable();
            $table->string('currency_code', 10);
            $table->unsignedTinyInteger('decimals');
            $table->foreignId('money_account_id')->unique()->constrained()->restrictOnDelete();
            // Sync position: EVM block number / TRON millisecond timestamp.
            $table->unsignedBigInteger('cursor')->nullable();
            $table->decimal('onchain_balance', 38, 18)->nullable();
            $table->timestamp('balance_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['wallet_id', 'token']);
            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        // Auto-categorisation rules for incoming inbox items.
        Schema::create('wallet_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // in | out | any
            $table->string('direction', 8)->default('any');
            $table->string('counterparty_address', 64)->nullable();
            $table->string('currency_code', 10)->nullable();
            // expense | income | ignore
            $table->string('action', 16);
            $table->foreignId('category_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $table->foreignId('counterparty_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description')->nullable();
            // Post immediately, or leave a draft for review.
            $table->boolean('auto_post')->default(false);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // The inbox: every on-chain movement of a tracked asset.
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wallet_token_id')->constrained()->cascadeOnDelete();
            $table->string('tx_hash', 100);
            // Position within the transaction (EVM log index / TRON event index).
            $table->unsignedInteger('log_index')->default(0);
            $table->unsignedBigInteger('block_number')->nullable();
            $table->timestamp('occurred_at');
            // in | out | self
            $table->string('direction', 8);
            $table->string('from_address', 64);
            $table->string('to_address', 64);
            $table->decimal('amount', 38, 18);
            $table->string('currency_code', 10);
            // Network fee paid by this wallet (native coin), once per tx hash.
            $table->decimal('fee_amount', 38, 18)->nullable();
            $table->string('fee_currency', 10)->nullable();
            // pending | categorised | ignored
            $table->string('status', 16)->default('pending');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('wallet_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['wallet_token_id', 'tx_hash', 'log_index', 'direction'], 'wallet_tx_unique');
            $table->index(['status', 'occurred_at']);
            $table->index('tx_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallet_rules');
        Schema::dropIfExists('wallet_tokens');
        Schema::dropIfExists('wallets');
    }
};
