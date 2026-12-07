<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SHOW-1: the website before sign-in (null: as configured), the sectors shown (null: all) and the live demos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mkt_sites', function (Blueprint $table) {
            $table->boolean('website_first')->nullable();
            $table->json('sectors')->nullable();
            $table->boolean('demos_on')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('mkt_sites', function (Blueprint $table) {
            $table->dropColumn(['website_first', 'sectors', 'demos_on']);
        });
    }
};
