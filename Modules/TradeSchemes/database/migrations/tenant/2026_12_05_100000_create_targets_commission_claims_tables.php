<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-4a-2: targets, achievement, commission and claims (in the client's database).
 *
 * - ts_targets: what dealers should buy in a month or quarter, by value (minor) or quantity (milli).
 *   draft → pending → active → closed; sent back = rejected (editable again).
 * - ts_target_lines: per dealer, all items or one item or one category (brand), the amount to reach.
 * - ts_commission_plans: commission on what dealers were invoiced (delivered less returns) or paid (cleared money),
 *   for the dealers of a target (rate by how much of the target was reached) or of a unit, tier and / or territory (one flat rate).
 *   draft → pending → active → ended; sent back = rejected.
 * - ts_commission_slabs: from an achievement % the rate in basis points of the base.
 * - ts_commission_runs / ts_commission_lines: a plan worked out for a finished period, per dealer: base, target,
 *   achieved, achievement (basis points), rate and commission. draft → pending → approved (claims made) or rejected.
 * - ts_claims: what is owed to a dealer (cash-back of an ended scheme, commission of an approved run); the amount never
 *   changes. pending → approved → settled (a draft credit note in Accounting) or rejected. open_key keeps one open claim
 *   per kind, source and dealer (cleared when rejected, so a new one can be made).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ts_targets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->json('name');
            $table->string('basis', 10);
            $table->string('period', 10);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->ulid('submitted_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status', 'starts_on']);
        });

        Schema::create('ts_target_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('target_id');
            $table->ulid('dealer_id');
            $table->ulid('item_id')->nullable();
            $table->ulid('category_id')->nullable();
            $table->bigInteger('amount');
            $table->timestamps();

            $table->index(['organization_id', 'target_id']);
            $table->index(['organization_id', 'dealer_id']);
        });

        Schema::create('ts_commission_plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->json('name');
            $table->string('basis', 12);
            $table->ulid('target_id')->nullable();
            $table->ulid('tier_id')->nullable();
            $table->ulid('territory_id')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->ulid('submitted_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('ts_commission_slabs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('plan_id');
            $table->unsignedInteger('min_achievement_pct');
            $table->unsignedInteger('rate_bp');
            $table->timestamps();

            $table->unique(['plan_id', 'min_achievement_pct']);
        });

        Schema::create('ts_commission_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('plan_id');
            $table->string('number', 30);
            $table->string('basis', 12);
            $table->date('period_from');
            $table->date('period_to');
            $table->char('currency', 3);
            $table->bigInteger('total_minor')->default(0);
            $table->string('status', 20);
            $table->ulid('created_by');
            $table->ulid('submitted_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status_reason', 300)->nullable();
            $table->string('open_key', 80)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->unique(['organization_id', 'open_key']);
            $table->index(['organization_id', 'plan_id']);
        });

        Schema::create('ts_commission_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('run_id');
            $table->ulid('dealer_id');
            $table->bigInteger('base_minor');
            $table->bigInteger('target_amount')->nullable();
            $table->bigInteger('achieved')->nullable();
            $table->unsignedInteger('achievement_bp')->nullable();
            $table->unsignedInteger('rate_bp');
            $table->bigInteger('amount_minor');
            $table->timestamps();

            $table->unique(['run_id', 'dealer_id']);
        });

        Schema::create('ts_claims', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->ulid('dealer_id');
            $table->string('kind', 20);
            $table->ulid('scheme_id')->nullable();
            $table->ulid('run_id')->nullable();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->ulid('credit_note_id')->nullable();
            $table->ulid('created_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->ulid('settled_by')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->string('status_reason', 300)->nullable();
            $table->string('open_key', 80)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'open_key']);
            $table->index(['organization_id', 'dealer_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['ts_claims', 'ts_commission_lines', 'ts_commission_runs', 'ts_commission_slabs', 'ts_commission_plans', 'ts_target_lines', 'ts_targets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
