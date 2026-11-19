<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-3a: product development (in the client's database).
 *
 * organization_id is the company on every table; unit_id the branch or
 * department a record belongs to. Styles, orders and stock items are
 * FactoryErp's and Inventory's, buyers CRM's: only their ids are kept here.
 * Money is integer minor units with its currency code; quantities are
 * thousandths (consumption_milli, smv_milli), shares basis points (_bp).
 *
 * - pd_sample_types: kinds of samples (proto, fit, PP …), from a preset, editable.
 * - pd_cost_components: lines a cost sheet is made of (fabric, trims, wash, commercial %).
 * - pd_tech_packs (+ files): a style's spec sheet and files, version by version; released = read-only.
 * - pd_samples: a sample asked for, made, sent and decided by the buyer, round by round.
 * - pd_cost_sheets (+ lines): what one style costs and its price, revision by revision; approved = read-only.
 * - pd_sequences: running numbers per kind and year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pd_sample_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('pd_cost_components', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            // material (consumption x price), fixed (an amount), percent (of the costs above it)
            $table->string('kind', 20);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('pd_tech_packs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('style_id');
            $table->unsignedInteger('version_no');
            // draft, released, superseded
            $table->string('status', 20);
            // Measurement points: unit, and per point a code, name, tolerance and a value per size.
            $table->json('specs')->nullable();
            $table->text('note')->nullable();
            $table->ulid('created_by')->nullable();
            $table->ulid('released_by')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'style_id', 'version_no']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('pd_tech_pack_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('tech_pack_id');
            // sketch, spec, artwork, pattern, other
            $table->string('kind', 20);
            $table->string('title', 150);
            $table->string('file_path', 300);
            $table->string('mime', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->ulid('uploaded_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'tech_pack_id']);
        });

        Schema::create('pd_samples', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40);
            $table->unsignedSmallInteger('round');
            $table->ulid('previous_id')->nullable();
            $table->ulid('style_id');
            $table->ulid('buyer_id')->nullable();
            $table->ulid('sample_type_id');
            $table->ulid('tech_pack_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->string('variant_key', 191)->nullable();
            $table->date('requested_on');
            $table->date('due_on');
            $table->date('sent_on')->nullable();
            $table->string('courier_ref', 100)->nullable();
            // requested, in_work, sent, approved, rejected, cancelled
            $table->string('status', 20);
            $table->text('buyer_comment')->nullable();
            $table->date('decided_on')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->ulid('owner_id')->nullable();
            $table->text('note')->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number', 'round']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status', 'due_on']);
            $table->index(['organization_id', 'style_id']);
        });

        Schema::create('pd_cost_sheets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('style_id');
            $table->string('number', 40);
            $table->unsignedInteger('revision');
            $table->char('currency_code', 3);
            // Pieces the sheet is written for: 12 = per dozen (the style's consumption basis), 1 = per piece.
            $table->unsignedSmallInteger('per_pieces');
            $table->unsignedInteger('smv_milli')->default(0);
            $table->unsignedBigInteger('cost_per_minute_milli')->default(0);
            $table->unsignedInteger('overhead_bp')->default(0);
            $table->unsignedInteger('profit_bp')->default(0);
            $table->unsignedBigInteger('material_minor')->default(0);
            $table->unsignedBigInteger('labour_minor')->default(0);
            $table->unsignedBigInteger('other_minor')->default(0);
            $table->unsignedBigInteger('overhead_minor')->default(0);
            $table->unsignedBigInteger('total_cost_minor')->default(0);
            $table->unsignedBigInteger('profit_minor')->default(0);
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->unsignedBigInteger('piece_price_minor')->default(0);
            // draft, submitted, approved, superseded
            $table->string('status', 20);
            $table->string('return_reason', 500)->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('note')->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number', 'revision']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'style_id', 'status']);
        });

        Schema::create('pd_cost_sheet_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('cost_sheet_id');
            $table->ulid('component_id')->nullable();
            // material, fixed, percent (copied from the component)
            $table->string('kind', 20);
            $table->ulid('item_id')->nullable();
            $table->string('description', 150)->nullable();
            $table->unsignedBigInteger('consumption_milli')->default(0);
            $table->unsignedInteger('wastage_bp')->default(0);
            $table->unsignedBigInteger('unit_price_minor')->default(0);
            $table->unsignedInteger('rate_bp')->default(0);
            $table->unsignedBigInteger('amount_minor')->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['organization_id', 'cost_sheet_id']);
        });

        Schema::create('pd_sequences', function (Blueprint $table) {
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
        foreach (['pd_sequences', 'pd_cost_sheet_lines', 'pd_cost_sheets', 'pd_samples', 'pd_tech_pack_files', 'pd_tech_packs', 'pd_cost_components', 'pd_sample_types'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
