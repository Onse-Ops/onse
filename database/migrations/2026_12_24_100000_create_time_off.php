<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People calendar: each company's leave policy and holidays, time-off
 * requests, company events, and consent to show one's birthday.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            // Null: no leave allowance tracked for this company.
            $table->decimal('annual_leave_days', 5, 1)->nullable();
            // Unused days that move to next year (at most).
            $table->decimal('leave_carry_over_days', 5, 1)->default(0);
            $table->unsignedSmallInteger('notice_period_days')->nullable();
            // ISO weekdays worked (1 = Monday … 7 = Sunday); null = Monday to Friday.
            $table->json('work_week')->nullable();
        });

        Schema::table('engagements', function (Blueprint $table) {
            // Per-person exceptions to the company's policy.
            $table->decimal('annual_leave_days', 5, 1)->nullable();
            $table->unsignedSmallInteger('notice_period_days')->nullable();
        });

        Schema::table('persons', function (Blueprint $table) {
            // Consent: colleagues see the day and month (never the year).
            $table->boolean('share_birthday')->default(false);
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('name');
            // Same day every year (the year of `date` is when it starts).
            $table->boolean('recurring')->default(false);
            $table->timestamps();
            $table->index(['entity_id', 'date']);
        });

        Schema::create('time_off_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')->constrained('persons')->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained();
            $table->string('type', 20);
            $table->date('start_date');
            $table->date('end_date');
            // Half days: starts after lunch / ends at lunch.
            $table->boolean('start_half')->default(false);
            $table->boolean('end_half')->default(false);
            // Working days taken (weekends and holidays excluded).
            $table->decimal('days', 5, 1);
            $table->string('status', 20)->default('requested');
            $table->text('note')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->index(['entity_id', 'start_date']);
            $table->index(['person_id', 'start_date']);
        });

        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            // Null: the whole group.
            $table->foreignId('entity_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('kind', 20)->default('event');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('time', 5)->nullable();
            $table->boolean('recurring')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('start_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
        Schema::dropIfExists('time_off_requests');
        Schema::dropIfExists('holidays');
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('share_birthday'));
        Schema::table('engagements', fn (Blueprint $table) => $table->dropColumn(['annual_leave_days', 'notice_period_days']));
        Schema::table('entities', fn (Blueprint $table) => $table->dropColumn(['annual_leave_days', 'leave_carry_over_days', 'notice_period_days', 'work_week']));
    }
};
