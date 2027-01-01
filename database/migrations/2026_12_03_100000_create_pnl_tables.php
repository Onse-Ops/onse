<?php

use App\Modules\Edition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 6 (PRD §8): P&L structure, account mapping, budgets, alerts.
     */
    public function up(): void
    {
        Schema::create('pnl_lines', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('kind', 16)->default('line'); // line | subtotal
            $table->string('type', 16)->default('expense'); // revenue | expense (display)
            $table->unsignedInteger('position');
            $table->timestamps();
        });

        Schema::table('gl_accounts', function (Blueprint $table) {
            $table->foreignId('pnl_line_id')->nullable()->constrained('pnl_lines')->nullOnDelete();
        });

        Schema::create('budget_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->string('name');
            $table->string('status', 16)->default('draft'); // draft | approved | locked
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['year', 'name']);
        });

        Schema::create('budget_amounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pnl_line_id')->constrained('pnl_lines')->cascadeOnDelete();
            $table->date('month'); // first day
            $table->decimal('amount', 38, 18); // entity's functional currency; income/cost as positive
            $table->timestamps();

            $table->unique(['budget_version_id', 'entity_id', 'pnl_line_id', 'month']);
        });

        // One alert per entity, line and month (and budget version).
        Schema::create('pnl_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pnl_line_id')->constrained('pnl_lines')->cascadeOnDelete();
            $table->date('month');
            $table->decimal('actual', 38, 18);
            $table->decimal('budget', 38, 18);
            $table->timestamps();

            $table->unique(['budget_version_id', 'entity_id', 'pnl_line_id', 'month']);
        });

        // Default structure and mapping of the template accounts.
        $now = now();
        $ids = [];
        $template = Edition::current()->pnlTemplate();
        foreach ($template['lines'] as $i => $line) {
            $ids[$line['code']] = DB::table('pnl_lines')->insertGetId([...$line, 'position' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ($template['accounts'] as $code => $line) {
            DB::table('gl_accounts')->where('code', $code)->whereNull('pnl_line_id')->update(['pnl_line_id' => $ids[$line]]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pnl_alerts');
        Schema::dropIfExists('budget_amounts');
        Schema::dropIfExists('budget_versions');
        Schema::table('gl_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pnl_line_id');
        });
        Schema::dropIfExists('pnl_lines');
    }
};
