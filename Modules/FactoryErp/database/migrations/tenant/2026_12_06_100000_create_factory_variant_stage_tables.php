<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MF-0a: the factory core for any industry, not only garments.
 *
 * - fac_attribute_sets + fac_attributes: what a product varies by, as data
 *   (garments: Size, Colour; furniture: Wood, Finish, Size; food: Flavour,
 *   Pack size). At most three attributes per set, each with values to pick from.
 * - fac_stage_templates + fac_stages: the steps a product goes through
 *   (cut → sew → wash → finish → pack). counts_as says which existing step
 *   reports into the stage; later steps record output on every stage.
 * - fac_terms: the words the screens use (Style or Product, Buyer or Customer).
 * - fac_styles: the attribute set and stage template, and its own attributes
 *   with values in order ([{"code": "size", "values": ["S", "M"]}, ...])
 *   instead of the fixed sizes and colours.
 * - Every line kept per size and colour now keeps a variant key: the
 *   values in the style's attribute order joined by "|" ("M|Navy"), "" for
 *   a product without attributes. A BOM line's key may leave a value empty
 *   ("|Navy": every size in Navy) or be null (every piece).
 *
 * Decided 2026-11-18: rows kept by size and colour were test data and are
 * dropped, not converted. down() brings the old columns back, empty.
 */
return new class extends Migration
{
    /** Tables whose lines were per size and colour; index names that used them. */
    private const LINES = [
        'fac_order_lines' => 'fac_order_lines_cell_unique',
        'fac_cutting_lines' => null,
        'fac_output_lines' => null,
        'fac_receipt_lines' => null,
        'fac_shipment_cartons' => null,
        'fac_bom_lines' => null,
    ];

    public function up(): void
    {
        Schema::create('fac_attribute_sets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fac_attribute_sets_code_unique');
        });

        Schema::create('fac_attributes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('attribute_set_id');
            $table->string('code', 20);
            $table->json('name');
            // Values offered when a product is set up; a product may add its own.
            $table->json('suggestions')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'attribute_set_id', 'code'], 'fac_attributes_code_unique');
        });

        Schema::create('fac_stage_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fac_stage_templates_code_unique');
        });

        Schema::create('fac_stages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('stage_template_id');
            $table->string('code', 20);
            $table->json('name');
            // null | cut | sew | receive | pack | ship
            $table->string('counts_as', 10)->nullable();
            $table->boolean('is_qc_point')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'stage_template_id', 'code'], 'fac_stages_code_unique');
        });

        Schema::create('fac_terms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            // style | buyer | order | line
            $table->string('key', 20);
            $table->json('label');
            $table->timestamps();

            $table->unique(['organization_id', 'key'], 'fac_terms_key_unique');
        });

        Schema::table('fac_styles', function (Blueprint $table) {
            $table->dropColumn(['sizes', 'colors']);
        });
        Schema::table('fac_styles', function (Blueprint $table) {
            $table->ulid('attribute_set_id')->nullable()->after('product_type');
            $table->ulid('stage_template_id')->nullable()->after('attribute_set_id');
            $table->json('variant_values')->nullable()->after('stage_template_id');
        });

        foreach (self::LINES as $name => $index) {
            if ($index !== null) {
                Schema::table($name, fn (Blueprint $table) => $table->dropUnique($index));
            }
            // Old rows are per size and colour: they cannot be read without them.
            DB::table($name)->delete();
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['size', 'color']));
            Schema::table($name, function (Blueprint $table) use ($name) {
                $column = $table->string('variant_key', 191);
                // A BOM line without a key is for every piece.
                $name === 'fac_bom_lines' ? $column->nullable() : $column->default('');
            });
        }
        Schema::table('fac_order_lines', fn (Blueprint $table) => $table->unique(['organization_id', 'order_id', 'variant_key'], 'fac_order_lines_variant_unique'));
    }

    public function down(): void
    {
        Schema::table('fac_order_lines', fn (Blueprint $table) => $table->dropUnique('fac_order_lines_variant_unique'));
        foreach (self::LINES as $name => $index) {
            DB::table($name)->delete();
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('variant_key'));
            Schema::table($name, function (Blueprint $table) use ($name) {
                $nullable = $name === 'fac_bom_lines';
                $table->string('size', 20)->nullable($nullable)->default($nullable ? null : '');
                $table->string('color', 40)->nullable($nullable)->default($nullable ? null : '');
            });
            if ($index !== null) {
                Schema::table($name, fn (Blueprint $table) => $table->unique(['organization_id', 'order_id', 'size', 'color'], $index));
            }
        }

        Schema::table('fac_styles', fn (Blueprint $table) => $table->dropColumn(['attribute_set_id', 'stage_template_id', 'variant_values']));
        Schema::table('fac_styles', function (Blueprint $table) {
            $table->json('sizes')->nullable();
            $table->json('colors')->nullable();
        });

        Schema::dropIfExists('fac_terms');
        Schema::dropIfExists('fac_stages');
        Schema::dropIfExists('fac_stage_templates');
        Schema::dropIfExists('fac_attributes');
        Schema::dropIfExists('fac_attribute_sets');
    }
};
