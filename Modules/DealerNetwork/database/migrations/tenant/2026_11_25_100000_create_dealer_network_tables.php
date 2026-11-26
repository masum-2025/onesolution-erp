<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-0a: dealer network (in the client's database).
 *
 * organization_id is the company on every table; unit_id the branch or
 * department that looks after a dealer. Contacts are Crm's and customers
 * (parties) Accounting's: only their ids are kept here. Places are
 * micro-degrees (latitude_micro = latitude × 1,000,000).
 *
 * - dn_levels: the levels of the sales territory tree (zone → region → area → territory), from a preset, editable.
 * - dn_territories: the tree; a territory sits one level below its parent.
 * - dn_tiers: kinds of trading partner (distributor, dealer, retailer); "primary" buys from the company, "secondary" from a dealer.
 * - dn_channels: kinds of outlet (grocery, pharmacy, wholesale …).
 * - dn_dealers: distributors, dealers and retailers with their territory, tier, status and papers.
 * - dn_dealer_files: KYC papers, agreements and photos (stored outside public, opened by signed link).
 * - dn_assignments: which staff look after which territories (and everything below them).
 * - dn_sequences: running dealer numbers per year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dn_levels', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            // 1 = top of the tree
            $table->unsignedTinyInteger('depth');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'depth']);
        });

        Schema::create('dn_territories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('level_id');
            $table->ulid('parent_id')->nullable();
            $table->string('code', 30);
            $table->json('name');
            $table->boolean('is_active')->default(true);
            $table->ulid('updated_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
            $table->index(['organization_id', 'parent_id']);
        });

        Schema::create('dn_tiers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            // primary = buys from the company; secondary = buys from a primary dealer (an outlet)
            $table->string('kind', 20);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('dn_channels', function (Blueprint $table) {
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

        Schema::create('dn_dealers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('territory_id');
            $table->ulid('tier_id');
            $table->ulid('channel_id')->nullable();
            // a secondary (outlet) is served by a primary dealer
            $table->ulid('parent_dealer_id')->nullable();
            $table->string('number', 30);
            $table->string('name', 150);
            $table->string('owner_name', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->json('address')->nullable();
            $table->integer('latitude_micro')->nullable();
            $table->integer('longitude_micro')->nullable();
            // A / B / C by potential (set by hand now; worked out from sales later)
            $table->string('outlet_class', 1)->nullable();
            // registration numbers by the company's fields (rule dealer_network.registration_fields)
            $table->json('registration')->nullable();
            // prospect → pending (sent for approval) → active ⇄ suspended → closed
            $table->string('status', 20);
            $table->ulid('crm_contact_id')->nullable();
            $table->ulid('acc_party_id')->nullable();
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
            $table->index(['organization_id', 'territory_id', 'status']);
            $table->index(['organization_id', 'parent_dealer_id']);
        });

        Schema::create('dn_dealer_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('dealer_id');
            // kyc, agreement, photo, other
            $table->string('kind', 20);
            $table->string('title', 150);
            $table->string('file_path', 300);
            $table->string('mime', 120);
            $table->unsignedInteger('size_bytes');
            $table->ulid('uploaded_by');
            $table->timestamps();

            $table->index(['organization_id', 'dealer_id']);
        });

        Schema::create('dn_assignments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('user_id');
            $table->ulid('territory_id');
            $table->ulid('assigned_by');
            $table->timestamps();

            $table->unique(['organization_id', 'user_id', 'territory_id']);
        });

        Schema::create('dn_sequences', function (Blueprint $table) {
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
        foreach (['dn_sequences', 'dn_assignments', 'dn_dealer_files', 'dn_dealers', 'dn_channels', 'dn_tiers', 'dn_territories', 'dn_levels'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
