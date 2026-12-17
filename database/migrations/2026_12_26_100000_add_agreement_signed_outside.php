<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            // Signed before it reached Onse (paper, another tool): the date it
            // was signed, and who recorded the uploaded copy.
            $table->date('signed_on')->nullable()->after('completed_at');
            $table->foreignId('recorded_by')->nullable()->after('signed_on')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn('signed_on');
        });
    }
};
