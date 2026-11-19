<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-2a: what a merchandiser does between a buyer's first question and the
 * goods leaving the factory (in the client's database).
 *
 * organization_id is the company on every table; unit_id the branch or
 * department a record belongs to. Buyers are CRM organizations, styles and
 * orders FactoryErp's, requisitions Procurement's: only their ids are kept
 * here, never a copy. Money is integer minor units with its currency code.
 *
 * - mer_inquiries: what a buyer asked for (style, pieces, target price and date).
 * - mer_quotations: prices given to the buyer, revision by revision; never changed once sent.
 * - mer_amendments: the buyer's changes to an order, with the reason, old and new values.
 * - mer_tna_templates (+ tasks): milestones counted from the ship date or the order date.
 * - mer_tna_plans (+ tasks): one order's milestones with planned and actual dates.
 * - mer_bookings: the requisition raised for an order's materials.
 * - mer_sequences: running numbers per kind and year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mer_inquiries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40);
            $table->ulid('buyer_id');
            $table->ulid('style_id')->nullable();
            $table->string('title', 150);
            $table->string('season', 40)->nullable();
            $table->unsignedInteger('quantity');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('target_price_minor')->nullable();
            $table->date('target_ship_on')->nullable();
            $table->date('received_on');
            $table->ulid('merchandiser_id')->nullable();
            // open, quoted, won, lost, cancelled
            $table->string('status', 20);
            $table->string('lost_reason', 500)->nullable();
            $table->ulid('factory_order_id')->nullable();
            $table->text('note')->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->unique(['organization_id', 'factory_order_id']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'buyer_id']);
        });

        Schema::create('mer_quotations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->foreignUlid('inquiry_id')->constrained('mer_inquiries')->restrictOnDelete();
            $table->string('number', 40);
            $table->unsignedSmallInteger('revision');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedInteger('quantity');
            $table->string('incoterm', 3);
            $table->string('payment_terms', 200)->nullable();
            $table->date('valid_until');
            // draft, submitted, approved, sent, accepted, rejected, superseded
            $table->string('status', 20);
            $table->string('return_reason', 500)->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->text('note')->nullable();
            $table->ulid('created_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number', 'revision']);
            $table->unique(['inquiry_id', 'revision']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('mer_amendments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('factory_order_id');
            $table->unsignedSmallInteger('sequence');
            // The order's version when asked; applying later needs the same.
            $table->unsignedInteger('order_version');
            // {"ship_on": {"old": "...", "new": "..."}, "lines": {"old": 840, "new": 900, "set": [...]}, ...}
            $table->json('changes');
            $table->string('reason', 500);
            // pending, applied, rejected
            $table->string('status', 20);
            $table->string('reject_reason', 500)->nullable();
            $table->ulid('requested_by')->nullable();
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['factory_order_id', 'sequence']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('mer_tna_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('mer_tna_template_tasks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('template_id')->constrained('mer_tna_templates')->cascadeOnDelete();
            $table->string('code', 30);
            $table->json('name');
            // ship_on (counted back from the ship date) or order_on (forward from the order date)
            $table->string('anchor', 10);
            $table->smallInteger('offset_days');
            $table->string('department', 60)->nullable();
            $table->boolean('is_critical')->default(false);
            $table->unsignedSmallInteger('sort_order');

            $table->unique(['template_id', 'code']);
        });

        Schema::create('mer_tna_plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('factory_order_id');
            $table->ulid('template_id')->nullable();
            // The dates the planned dates were counted from.
            $table->date('ship_on');
            $table->date('order_on');
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'factory_order_id']);
            $table->unique(['organization_id', 'op_id']);
        });

        Schema::create('mer_tna_tasks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('plan_id')->constrained('mer_tna_plans')->cascadeOnDelete();
            $table->string('code', 30);
            $table->json('name');
            $table->string('anchor', 10);
            $table->smallInteger('offset_days');
            $table->string('department', 60)->nullable();
            $table->boolean('is_critical')->default(false);
            $table->date('planned_on');
            $table->date('actual_on')->nullable();
            $table->ulid('owner_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['plan_id', 'code']);
            $table->index(['organization_id', 'planned_on']);
            $table->index(['organization_id', 'owner_id']);
        });

        Schema::create('mer_bookings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('factory_order_id');
            $table->ulid('requisition_id');
            $table->ulid('booked_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'factory_order_id']);
        });

        Schema::create('mer_sequences', function (Blueprint $table) {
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
        foreach (['mer_sequences', 'mer_bookings', 'mer_tna_tasks', 'mer_tna_plans', 'mer_tna_template_tasks', 'mer_tna_templates', 'mer_amendments', 'mer_quotations', 'mer_inquiries'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
