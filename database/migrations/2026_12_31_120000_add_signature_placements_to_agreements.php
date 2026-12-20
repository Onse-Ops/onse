<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where signatures go on an uploaded PDF: boxes per signer (position),
     * page and kind, in fractions of the page as displayed. On completion
     * they are stamped into a copy; `stamped` says the signed file is that
     * copy (plus the certificate), not the certificate alone.
     */
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->json('placements')->nullable();
            $table->boolean('stamped')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn(['placements', 'stamped']);
        });
    }
};
