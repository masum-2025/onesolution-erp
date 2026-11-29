<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-5d-1: the journal a no-code record went into the books with (ledger_posting), and the one that
 * posted it back. Accounting's journals stay its own; only their ids are kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nocode_records', function (Blueprint $table) {
            $table->ulid('journal_id')->nullable()->after('op_id');
            $table->ulid('reversal_journal_id')->nullable()->after('journal_id');
        });
    }

    public function down(): void
    {
        Schema::table('nocode_records', function (Blueprint $table) {
            $table->dropColumn(['journal_id', 'reversal_journal_id']);
        });
    }
};
