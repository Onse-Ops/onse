<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contract terms of an entity (merge fields entity.governing_law and
     * entity.courts) and per-agreement values a template asks for
     * ({{fill.project_name}}).
     */
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->string('governing_law')->nullable();
            $table->string('dispute_courts', 500)->nullable();
        });
        Schema::table('agreements', function (Blueprint $table) {
            $table->json('fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agreements', fn (Blueprint $table) => $table->dropColumn('fields'));
        Schema::table('entities', fn (Blueprint $table) => $table->dropColumn(['governing_law', 'dispute_courts']));
    }
};
