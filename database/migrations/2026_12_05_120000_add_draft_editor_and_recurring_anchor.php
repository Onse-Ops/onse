<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Four-eyes: whoever last changed a draft cannot approve it either.
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Recurring dates are anchor + n × interval (no month-end drift).
        Schema::table('recurring_templates', function (Blueprint $table) {
            $table->date('anchor_date')->nullable();
            $table->unsignedInteger('occurrences')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['anchor_date', 'occurrences']);
        });
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('last_edited_by');
        });
    }
};
