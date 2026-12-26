<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-instance write sequence for the audit hash chain. created_at has
 * second precision and ids are UUIDs, so neither orders same-second entries.
 * Existing rows keep seq NULL and are ordered before sequenced ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('approval-flow.table_prefix', 'approval_').'logs';

        if (Schema::hasColumn($table, 'seq')) {
            return;
        }

        Schema::table($table, function (Blueprint $t) {
            $t->unsignedBigInteger('seq')->nullable()->after('instance_id');
            $t->unique(['instance_id', 'seq']);
        });
    }

    public function down(): void
    {
        $table = config('approval-flow.table_prefix', 'approval_').'logs';

        if (! Schema::hasColumn($table, 'seq')) {
            return;
        }

        Schema::table($table, function (Blueprint $t) {
            $t->dropUnique(['instance_id', 'seq']);
            $t->dropColumn('seq');
        });
    }
};
