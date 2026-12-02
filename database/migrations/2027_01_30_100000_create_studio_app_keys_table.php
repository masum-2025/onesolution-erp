<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * VB-6c: who owns a no-code app's key, platform-wide. An app's permissions
 * ("{app}.view"), rules ("nocode.{app}.…") and texts ("{app}::…") are
 * registered by its key for the whole platform, so two partners can never
 * publish the same key. The first publish claims it; the unique index
 * decides between two at once. Keys the house partner already published
 * are claimed for it here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_app_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 31)->unique('studio_app_keys_key_unique');
            $table->foreignUlid('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignUlid('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('partner_id', 'studio_app_keys_partner_index');
        });

        $now = now();
        $rows = DB::table('studio_publications')->select('key', 'partner_id')->distinct()->orderBy('key')->get()->unique('key');
        foreach ($rows as $row) {
            DB::table('studio_app_keys')->insert([
                'id' => (string) Str::ulid(), 'key' => $row->key, 'partner_id' => $row->partner_id,
                'claimed_by' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_app_keys');
    }
};
