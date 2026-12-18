<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contracts, NDAs, certificates… with a counterparty. Each file is
     * between one of our companies and them, and only people with access to
     * that company see it. Files are encrypted at rest (CounterpartyDocuments).
     */
    public function up(): void
    {
        Schema::create('counterparty_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('counterparty_id')->constrained()->restrictOnDelete();
            // Our side of the contract; DeleteEntity refuses while files exist.
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('type', 32);
            $table->string('title', 160)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 128);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expiry_reminded_at')->nullable();
            $table->timestamps();
            $table->index(['counterparty_id', 'entity_id']);
            $table->index('expires_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counterparty_documents');
    }
};
