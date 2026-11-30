<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legal entities of the holding. Phase 0 keeps the minimum needed to scope
     * roles; ownership, officers and registration details arrive in Phase 1.
     */
    public function up(): void
    {
        Schema::create('entities', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->char('country', 2)->nullable();
            $table->char('functional_currency', 3)->default('EUR');
            $table->string('status', 16)->default('active')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entities');
    }
};
