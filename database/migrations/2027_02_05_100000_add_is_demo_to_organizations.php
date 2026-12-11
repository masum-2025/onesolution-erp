<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** SHOW-5a: a client (top organization) that only holds the public demos; it is never billed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false);
        });

        $roots = DB::table('organizations')->whereIn('id', DB::table('platform_demos')->select('organization_id'))->distinct()->pluck('root_id');
        DB::table('organizations')->whereIn('id', $roots)->update(['is_demo' => true]);
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
    }
};
