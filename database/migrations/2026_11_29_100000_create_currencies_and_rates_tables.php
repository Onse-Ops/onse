<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->string('code', 10)->primary();
            $table->string('name');
            // fiat | crypto | stablecoin
            $table->string('kind', 16)->default('fiat');
            // Precision for amounts in this currency (2 for EUR, 6 for USDT…).
            $table->unsignedTinyInteger('decimals')->default(2);
            // Price-feed id for crypto (CoinGecko), null for fiat.
            $table->string('feed_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Value of one unit of `currency_code` in EUR on `date` (EUR is the
        // pivot, as ECB publishes against it). X→Y = eur_value(X) / eur_value(Y).
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('currency_code', 10);
            $table->decimal('eur_value', 38, 18);
            // ecb | nbu | coingecko | manual
            $table->string('source', 16);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->cascadeOnDelete();
            $table->unique(['currency_code', 'date']);
            $table->index('date');
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currencies');
    }
};
