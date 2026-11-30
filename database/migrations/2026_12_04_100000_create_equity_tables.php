<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 7 (PRD §7.6): equity plans, grants with vesting, exercise and
     * cancellation events. Quantities are whole shares.
     */
    public function up(): void
    {
        Schema::create('equity_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('share_class')->nullable();
            $table->unsignedBigInteger('pool_size');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('equity_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equity_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('person_id')->constrained('persons')->restrictOnDelete();
            $table->foreignId('agreement_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 16); // options | rsu | shares | phantom
            $table->unsignedBigInteger('quantity');
            $table->decimal('strike_price', 38, 18)->nullable();
            $table->string('strike_currency', 10)->nullable();
            $table->date('grant_date');
            $table->date('vesting_start');
            $table->unsignedSmallInteger('cliff_months')->default(12);
            $table->unsignedSmallInteger('total_months')->default(48);
            $table->unsignedSmallInteger('frequency_months')->default(1); // 1 monthly, 3 quarterly, 12 yearly
            $table->text('acceleration')->nullable();
            $table->date('cancelled_on')->nullable(); // vesting stops; unvested forfeited
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('strike_currency')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('equity_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equity_grant_id')->constrained()->restrictOnDelete();
            $table->string('type', 16); // exercise | cancel
            $table->date('date');
            $table->unsignedBigInteger('quantity')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equity_events');
        Schema::dropIfExists('equity_grants');
        Schema::dropIfExists('equity_plans');
    }
};
