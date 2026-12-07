<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** FF-1a: visits of sales representatives to dealers and outlets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ff_visits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('employee_id');
            $table->ulid('user_id');
            // Attendance's timer the visit was made in
            $table->ulid('timer_id');
            $table->ulid('dealer_id');
            // the outlet's territory at the time of the visit
            $table->ulid('territory_id');
            // the employee while the visit runs: one at a time
            $table->ulid('open_for')->nullable()->unique();
            $table->date('work_date');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            // order, no_order, closed (the shop was shut)
            $table->string('outcome', 20)->nullable();
            $table->string('note', 300)->nullable();
            // matched, far, unmatched (the outlet has no saved point), no_location, vague
            $table->string('place_check', 20);
            $table->boolean('is_short')->default(false);
            $table->integer('latitude_micro')->nullable();
            $table->integer('longitude_micro')->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            // self, offline
            $table->string('source', 20);
            $table->string('start_op_id', 64);
            $table->string('finish_op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['employee_id', 'start_op_id']);
            $table->index(['organization_id', 'work_date']);
            $table->index(['employee_id', 'work_date']);
            $table->index('timer_id');
            $table->index(['dealer_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ff_visits');
    }
};
