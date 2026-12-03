<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-3a-2: a dealer's health score, worked out each night (one row per
 * dealer and day, kept as history): the score 0–100, its parts and their
 * inputs, and whether it warned or put the dealer on hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ds_health_scores', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('dealer_id');
            $table->date('scored_on');
            $table->unsignedTinyInteger('score');
            $table->json('parts');
            $table->boolean('warned')->default(false);
            $table->boolean('held')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->unique(['organization_id', 'dealer_id', 'scored_on']);
            $table->index(['organization_id', 'scored_on', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ds_health_scores');
    }
};
