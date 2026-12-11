<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SHOW-5f: every partner has its own demos, opened on its own address.
 * The demos made so far are the house partner's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_demos', function (Blueprint $table) {
            $table->foreignUlid('partner_id')->nullable()->after('id')->constrained('partners')->cascadeOnDelete();
        });

        $house = DB::table('partners')->where('is_house', true)->value('id');
        if ($house !== null) {
            DB::table('platform_demos')->whereNull('partner_id')->update(['partner_id' => $house]);
        }
        // Rows of a copy without a house partner have no owner to belong to.
        DB::table('platform_demos')->whereNull('partner_id')->delete();

        Schema::table('platform_demos', function (Blueprint $table) {
            $table->foreignUlid('partner_id')->nullable(false)->change();
            $table->dropUnique(['product']);
            $table->unique(['partner_id', 'product']);
        });
    }

    public function down(): void
    {
        // Only the house partner's demos fit the old "one demo per product" table.
        $house = DB::table('partners')->where('is_house', true)->value('id');
        DB::table('platform_demos')->where('partner_id', '!=', $house)->delete();

        Schema::table('platform_demos', function (Blueprint $table) {
            $table->dropUnique(['partner_id', 'product']);
            $table->unique(['product']);
            $table->dropConstrainedForeignId('partner_id');
        });
    }
};
