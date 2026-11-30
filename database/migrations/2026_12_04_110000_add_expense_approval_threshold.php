<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** PRD §5.4 approval rule: expenses above this need a second approver. */
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->decimal('expense_approval_threshold', 38, 18)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn('expense_approval_threshold');
        });
    }
};
