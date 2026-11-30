<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * agreements.filled_sensitive: the identifying values (pay, tax id,
     * address) a template filled into the body, encrypted, never sent to the
     * client: a body keeps revealing them after the records change.
     *
     * payroll_lines.skipped: "nothing to pay this month" for pay entered by
     * hand (hourly, per deliverable), kept when the run is recalculated.
     */
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->text('filled_sensitive')->nullable();
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->boolean('skipped')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn('filled_sensitive');
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropColumn('skipped');
        });
    }
};
