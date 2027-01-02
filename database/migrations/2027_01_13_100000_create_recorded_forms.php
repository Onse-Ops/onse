<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which form an entry came from, saved together with it, so that a form
     * sent twice (the answer got lost) is recorded once. Kept for some days.
     */
    public function up(): void
    {
        Schema::create('recorded_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('key', 64);
            $table->char('content', 64);
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->index();
            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recorded_forms');
    }
};
