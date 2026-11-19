<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-4a: production planning (in the client's database).
 *
 * organization_id is the company on every table; unit_id the branch or
 * department (the factory) a line belongs to. Lines, orders and styles are
 * FactoryErp's: only their ids are kept here. Minutes are thousandths
 * (smv_milli, capacity_milli = standard minutes the line can earn that
 * day, already times people and efficiency), shares basis points (_bp).
 *
 * - pp_capacities: a line's people, minutes a day and efficiency from a day on (history; the newest row on or before a day wins).
 * - pp_calendar_days: a day closed or with other working minutes, for one line or every line of a unit.
 * - pp_learning_curves: how fast a new style reaches full speed (day 1 50%, day 2 70% …); from a preset, editable.
 * - pp_plans: an order (part of it) on a line, with its worked-out start and end.
 * - pp_plan_days: what a plan takes of its line each day and its target pieces.
 * - pp_sequences: running numbers per kind and year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pp_capacities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('line_id');
            $table->date('effective_from');
            $table->unsignedSmallInteger('operators');
            $table->unsignedSmallInteger('minutes_per_day');
            $table->unsignedSmallInteger('efficiency_bp');
            $table->string('note', 300)->nullable();
            $table->ulid('updated_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'line_id', 'effective_from']);
        });

        Schema::create('pp_calendar_days', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            // null = every line of the unit
            $table->ulid('line_id')->nullable();
            $table->date('day');
            // closed, short (fewer minutes), overtime (more minutes, or work on a weekly day off)
            $table->string('kind', 20);
            $table->unsignedSmallInteger('minutes')->nullable();
            $table->string('note', 300)->nullable();
            $table->ulid('updated_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'unit_id', 'day']);
        });

        Schema::create('pp_learning_curves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            // percent of full speed on the plan's working day 1, 2, … (the last one goes on)
            $table->json('steps');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('pp_plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40);
            $table->ulid('line_id');
            $table->ulid('order_id');
            $table->ulid('style_id');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('smv_milli');
            $table->ulid('curve_id')->nullable();
            // the curve's steps when chosen: a later change of the curve leaves this plan alone
            $table->json('curve_steps')->nullable();
            // not before this day; a firm plan's is its start
            $table->date('earliest_on');
            $table->unsignedInteger('sequence');
            $table->date('start_on')->nullable();
            $table->date('end_on')->nullable();
            // draft, firm, done, cancelled
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->ulid('created_by');
            $table->ulid('firmed_by')->nullable();
            $table->timestamp('firmed_at')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'line_id', 'status']);
            $table->index(['organization_id', 'order_id']);
        });

        Schema::create('pp_plan_days', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('plan_id');
            $table->ulid('line_id');
            $table->date('day');
            $table->unsignedBigInteger('capacity_milli');
            $table->unsignedInteger('target');

            $table->index(['organization_id', 'line_id', 'day']);
            $table->index(['organization_id', 'plan_id']);
        });

        Schema::create('pp_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('kind', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('next');

            $table->unique(['organization_id', 'kind', 'year']);
        });
    }

    public function down(): void
    {
        foreach (['pp_sequences', 'pp_plan_days', 'pp_plans', 'pp_learning_curves', 'pp_calendar_days', 'pp_capacities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
