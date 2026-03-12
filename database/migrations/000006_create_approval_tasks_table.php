<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        $sentinelTenant = config('approval-flow.sentinel_tenant', '__SYSTEM__');

        Schema::create($prefix.'tasks', function (Blueprint $table) use ($prefix, $sentinelTenant) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->uuid('instance_id');
            $table->uuid('step_id');

            // Assignee (polymorphic)
            $table->string('assignee_type');
            $table->string('assignee_id');
            $table->string('original_assignee_type')->nullable();
            $table->string('original_assignee_id')->nullable();

            // State
            $table->enum('state', [
                'pending', 'approved', 'rejected', 'delegated', 'expired', 'auto_approved',
            ])->default('pending');

            // Optimistic lock
            $table->unsignedInteger('version')->default(1);

            // Idempotency
            $table->string('idempotency_key')->nullable();
            $table->timestamp('idempotency_expires_at')->nullable();

            // SLA
            $table->timestamp('due_at')->nullable();
            $table->timestamp('acted_at')->nullable();

            $table->text('comment')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            // Sentinel-normalized tenant for null-safe idempotency unique
            $table->string('tenant_key_idem')->storedAs("COALESCE(tenant_id, '{$sentinelTenant}')");

            // Scoped idempotency: one key per (tenant, instance)
            $table->unique(
                ['tenant_key_idem', 'instance_id', 'idempotency_key'],
                'tasks_idempotency_unique'
            );

            $table->foreign('instance_id')
                ->references('id')
                ->on($prefix.'instances')
                ->cascadeOnDelete();

            $table->index(['instance_id', 'state']);
            $table->index(['assignee_type', 'assignee_id', 'state']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'tasks');
    }
};
