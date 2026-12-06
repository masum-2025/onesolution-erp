<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ATT-4: timer attendance (clock in, break, resume, clock out).
 *
 * - att_timers: one stretch of work, dated the company's local day it
 *   started. open_for holds the employee while it runs (unique: one running
 *   timer per person) and is empty once it stopped.
 * - att_timer_marks: each tap as it happened (append-only); times worked
 *   out come from these, never from a clock running on the phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_timers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('employee_id');
            $table->ulid('open_for')->nullable()->unique();
            $table->date('work_date');
            // running, on_break, done, held (stopped by itself: no time counts until reviewed), rejected
            $table->string('status', 20);
            // auto_stopped, long_break: someone has to look at it
            $table->string('flag', 20)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('break_started_at')->nullable();
            $table->unsignedInteger('break_seconds')->default(0);
            $table->unsignedSmallInteger('worked_minutes')->default(0);
            $table->ulid('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 300)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['employee_id', 'work_date']);
            $table->index(['organization_id', 'work_date']);
        });

        Schema::create('att_timer_marks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->ulid('employee_id');
            $table->foreignUlid('timer_id')->constrained('att_timers')->restrictOnDelete();
            // in, break, resume, out
            $table->string('step', 10);
            $table->timestamp('marked_at')->nullable();
            // self, offline
            $table->string('source', 20);
            $table->string('op_id', 64);
            $table->integer('latitude_micro')->nullable();
            $table->integer('longitude_micro')->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->ulid('location_id')->nullable();
            $table->ulid('created_by')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'op_id']);
            $table->index(['timer_id', 'marked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_timer_marks');
        Schema::dropIfExists('att_timers');
    }
};
