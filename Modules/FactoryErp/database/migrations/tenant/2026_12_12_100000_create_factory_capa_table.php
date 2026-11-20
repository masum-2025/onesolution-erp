<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-7 part 3: corrective and preventive actions (CAPA).
 *
 * fac_capas: a quality problem (from a failed incoming lot, two reds in a
 * row at inline checks, a failed final inspection, or written by hand),
 * its root cause, the fix and how it is kept from coming back, an owner (a
 * member of the company) and a due day. open → done (by the owner or QC)
 * → closed by a manager who is not the owner (maker-checker), or
 * cancelled with a reason. Never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_capas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            // incoming | inline | inspection | manual
            $table->string('source_kind', 12);
            $table->ulid('source_id')->nullable();
            $table->string('title', 160);
            $table->text('problem');
            $table->text('root_cause')->nullable();
            $table->text('corrective')->nullable();
            $table->text('preventive')->nullable();
            $table->ulid('owner_id');
            $table->date('due_on');
            // open | done | closed | cancelled
            $table->string('status', 10)->default('open');
            $table->timestamp('done_at')->nullable();
            $table->ulid('done_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->ulid('closed_by')->nullable();
            $table->string('close_note', 500)->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_capas_number_unique');
            $table->unique(['organization_id', 'op_id'], 'fac_capas_op_unique');
            $table->index(['organization_id', 'status', 'due_on'], 'fac_capas_status_index');
            $table->index(['organization_id', 'source_kind', 'source_id'], 'fac_capas_source_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_capas');
    }
};
