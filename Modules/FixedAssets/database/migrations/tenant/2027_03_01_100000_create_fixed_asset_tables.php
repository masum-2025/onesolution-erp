<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-15: fixed assets, for every sector.
 *
 * - fixed_asset_categories: a kind of asset (name per language) with how it
 *   loses value: straight line over life_months, or reducing balance at
 *   rate_bp (basis points a year); residual_bp is kept at the end. cost_key
 *   is the posting key its cost goes to in the books.
 * - fixed_assets: one thing the company keeps: a tag (running number per
 *   company), where it is (unit and room), its cost and how it depreciates
 *   (copied from the category when it is registered, so later category
 *   changes never rewrite history), accumulated depreciation so far, who
 *   holds it now and its state.
 * - fixed_asset_assignments: handed to a person (an employee from HRM, a
 *   student from Education, or someone named here) and taken back.
 * - fixed_asset_moves: moved to another unit or room; never changed.
 * - fixed_asset_maintenance: a service, repair or inspection with its cost.
 * - fixed_asset_depreciation_runs / _lines: one posted month per company
 *   (unique) and what each asset lost in it; never changed.
 * - fixed_asset_disposals: sold, scrapped, donated or lost; asked by one
 *   person and decided by another (rule fixed_assets.disposal_needs_approval).
 *
 * Money is integer minor units with the currency code. Person ids from other
 * modules are kept as ids, never as foreign keys into their tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_asset_categories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 20);
            $table->json('name');
            $table->string('method', 20)->default('straight_line');
            $table->unsignedSmallInteger('life_months')->nullable();
            $table->unsignedInteger('rate_bp')->nullable();
            $table->unsignedInteger('residual_bp')->default(0);
            $table->string('cost_key', 40);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fa_categories_code_unique');
        });

        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('category_id');
            $table->unsignedInteger('tag_seq')->nullable();
            $table->string('tag_no', 30);
            $table->string('serial_no', 80)->nullable();
            $table->json('name');
            // Names in every language, tag and serial in lower case: one LIKE that works on any database.
            $table->string('search_text', 500)->nullable();
            $table->string('location', 100)->nullable();
            $table->string('supplier', 150)->nullable();
            $table->date('acquired_on');
            $table->date('warranty_until')->nullable();
            $table->bigInteger('cost_minor');
            $table->bigInteger('residual_minor')->default(0);
            $table->string('currency', 3);
            $table->string('method', 20);
            $table->unsignedSmallInteger('life_months')->nullable();
            $table->unsignedInteger('rate_bp')->nullable();
            // First month that loses value (its first day).
            $table->date('depreciation_from');
            // Last month posted (its last day); null: none yet.
            $table->date('depreciated_to')->nullable();
            $table->bigInteger('opening_depreciation_minor')->default(0);
            $table->bigInteger('accumulated_minor')->default(0);
            // How it was paid: cash, bank, payable (on credit), or none (already in the books).
            $table->string('paid_by', 10)->default('none');
            $table->ulid('journal_id')->nullable();
            $table->string('status', 15)->default('in_store');
            $table->string('condition', 10)->default('good');
            $table->string('holder_type', 10)->nullable();
            $table->ulid('holder_id')->nullable();
            $table->string('holder_name', 150)->nullable();
            $table->string('document_path')->nullable();
            $table->string('document_mime', 50)->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'tag_no'], 'fa_assets_tag_unique');
            $table->unique(['organization_id', 'op_id'], 'fa_assets_op_unique');
            $table->index(['organization_id', 'unit_id', 'status'], 'fa_assets_unit_index');
            $table->index(['organization_id', 'category_id'], 'fa_assets_category_index');
            $table->index(['organization_id', 'holder_type', 'holder_id'], 'fa_assets_holder_index');
        });

        Schema::create('fixed_asset_assignments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('asset_id');
            $table->string('holder_type', 10);
            $table->ulid('holder_id')->nullable();
            $table->string('holder_name', 150)->nullable();
            $table->date('assigned_on');
            $table->date('due_on')->nullable();
            $table->date('returned_on')->nullable();
            $table->string('condition_out', 10);
            $table->string('condition_in', 10)->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('assigned_by')->nullable();
            $table->ulid('returned_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->string('return_op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fa_assignments_op_unique');
            $table->unique(['organization_id', 'return_op_id'], 'fa_assignments_return_op_unique');
            $table->index(['organization_id', 'asset_id'], 'fa_assignments_asset_index');
            $table->index(['organization_id', 'holder_type', 'holder_id'], 'fa_assignments_holder_index');
        });

        Schema::create('fixed_asset_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('asset_id');
            $table->ulid('from_unit_id');
            $table->ulid('to_unit_id');
            $table->string('from_location', 100)->nullable();
            $table->string('to_location', 100)->nullable();
            $table->date('moved_on');
            $table->string('note', 500)->nullable();
            $table->ulid('moved_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'asset_id'], 'fa_moves_asset_index');
        });

        Schema::create('fixed_asset_maintenance', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('asset_id');
            $table->date('done_on');
            $table->string('kind', 12);
            $table->string('description', 500);
            $table->string('vendor', 150)->nullable();
            $table->bigInteger('cost_minor')->default(0);
            $table->string('currency', 3);
            $table->date('next_due_on')->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fa_maintenance_op_unique');
            $table->index(['organization_id', 'asset_id'], 'fa_maintenance_asset_index');
        });

        Schema::create('fixed_asset_depreciation_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            // YYYY-MM
            $table->string('period', 7);
            $table->date('period_end');
            $table->bigInteger('total_minor');
            $table->string('currency', 3);
            $table->unsignedInteger('asset_count');
            $table->ulid('journal_id')->nullable();
            $table->ulid('posted_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'period'], 'fa_runs_period_unique');
        });

        Schema::create('fixed_asset_depreciation_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('run_id');
            $table->ulid('asset_id');
            $table->bigInteger('amount_minor');
            $table->bigInteger('accumulated_minor');
            $table->timestamps();

            $table->unique(['run_id', 'asset_id'], 'fa_lines_run_asset_unique');
            $table->index(['organization_id', 'asset_id'], 'fa_lines_asset_index');
        });

        Schema::create('fixed_asset_disposals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('asset_id');
            $table->string('kind', 10);
            $table->date('disposed_on');
            $table->bigInteger('proceeds_minor')->default(0);
            $table->string('currency', 3);
            // Where the money went: cash, bank or none.
            $table->string('received_in', 10)->default('none');
            $table->bigInteger('book_value_minor')->nullable();
            // Positive: gain; negative: loss. Set when approved.
            $table->bigInteger('gain_minor')->nullable();
            $table->string('reason', 500);
            $table->string('status', 10)->default('pending');
            $table->ulid('requested_by')->nullable();
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->ulid('journal_id')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fa_disposals_op_unique');
            $table->index(['organization_id', 'status'], 'fa_disposals_status_index');
            $table->index(['organization_id', 'asset_id'], 'fa_disposals_asset_index');
        });
    }

    public function down(): void
    {
        foreach (['fixed_asset_disposals', 'fixed_asset_depreciation_lines', 'fixed_asset_depreciation_runs', 'fixed_asset_maintenance',
            'fixed_asset_moves', 'fixed_asset_assignments', 'fixed_assets', 'fixed_asset_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
