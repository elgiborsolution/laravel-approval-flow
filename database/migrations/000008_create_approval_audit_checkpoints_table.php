<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'audit_checkpoints', function (Blueprint $table) {
            $table->uuid('id')->primary(); // = batch_id referenced by logs
            $table->string('tenant_id')->nullable();

            // Batch hash: SHA-256 of concatenated entry_hashes
            $table->string('batch_hash', 64);

            // External anchor reference
            $table->string('anchor_ref')->nullable();

            // Batch time window
            $table->timestamp('window_start');
            $table->timestamp('window_end');

            // Segment boundaries
            $table->unsignedInteger('log_count')->default(0);
            $table->string('first_entry_hash', 64);
            $table->string('last_entry_hash', 64);

            // Cross-batch chain
            $table->uuid('prev_checkpoint_id')->nullable();
            $table->string('prev_batch_hash', 64)->nullable();

            // Lifecycle: open → sealed → anchored → purged
            $table->enum('state', ['open', 'sealed', 'anchored', 'purged'])->default('open');

            $table->timestamp('sealed_at')->nullable();
            $table->timestamp('anchored_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'state']);
            $table->index('state');
            $table->index(['window_start', 'window_end']);
        });

        // Self-reference added after the table (and its primary key) exist; Postgres needs the PK first
        Schema::table($prefix.'audit_checkpoints', function (Blueprint $table) use ($prefix) {
            $table->foreign('prev_checkpoint_id')
                ->references('id')
                ->on($prefix.'audit_checkpoints')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'audit_checkpoints');
    }
};
