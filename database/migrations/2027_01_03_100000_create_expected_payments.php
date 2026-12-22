<?php

use App\Commitments\ExpectedPayments;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per date a commitment falls due: what should be paid (or come
     * in) and whether it was. Kept once due, so a missed payment stays
     * visible until someone confirms or skips it.
     */
    public function up(): void
    {
        Schema::create('expected_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commitment_id')->constrained()->cascadeOnDelete();
            $table->date('due_on');
            $table->decimal('amount', 38, 18);
            $table->string('currency_code', 10);
            $table->string('status', 16)->default('open'); // open | paid | skipped
            $table->date('paid_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['commitment_id', 'due_on']);
            $table->index(['status', 'due_on']);
        });

        // So the calendar is filled right after the update, not after the next daily run.
        if (DB::table('commitments')->where('is_active', true)->exists()) {
            app(ExpectedPayments::class)->planAll();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expected_payments');
    }
};
