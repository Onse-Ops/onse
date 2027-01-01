<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 8); // in | out
            $table->string('text', 120);
            // The text's words as they are compared (App\Banking\BankText): one rule per set.
            $table->string('words', 255);
            $table->foreignId('category_id')->constrained('gl_accounts')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->nullable()->constrained()->nullOnDelete();
            // Book and post new lines right after an import, or only suggest.
            $table->boolean('auto_post')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entity_id', 'direction', 'words']);
        });

        Schema::table('bank_import_rows', function (Blueprint $table) {
            // The rule that booked it by itself.
            $table->foreignId('bank_rule_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bank_import_rows', fn (Blueprint $table) => $table->dropConstrainedForeignId('bank_rule_id'));
        Schema::dropIfExists('bank_rules');
    }
};
