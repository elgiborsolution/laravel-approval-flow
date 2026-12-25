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

        // MySQL needs CONCAT(); Postgres/SQLite concatenate with || (MySQL treats || as OR)
        $tenantKey = "COALESCE(tenant_id, '{$sentinelTenant}')";
        $concat = in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)
            ? "{$tenantKey} || ':' || approvable_type || ':' || approvable_id"
            : "CONCAT({$tenantKey}, ':', approvable_type, ':', approvable_id)";

        Schema::create($prefix.'instances', function (Blueprint $table) use ($prefix, $concat) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();

            // Polymorphic reference to the approvable entity
            $table->string('approvable_type');
            $table->string('approvable_id');

            // Links
            $table->uuid('workflow_id');
            $table->uuid('rule_id')->nullable();
            $table->uuid('current_step_id')->nullable();

            // State
            $table->enum('state', [
                'pending', 'approved', 'rejected', 'cancelled', 'expired',
            ])->default('pending');

            // Optimistic concurrency
            $table->unsignedInteger('version')->default(1);

            // Retention
            $table->boolean('is_skeleton')->default(false);

            // Submitter (polymorphic identity)
            $table->string('submitted_by_type')->nullable();
            $table->string('submitted_by_id')->nullable();

            $table->json('metadata')->nullable();
            $table->timestamps();

            // Generated column for null-safe pending uniqueness:
            // Only one pending instance per (tenant, approvable) at a time
            $table->string('pending_guard')->nullable()
                ->storedAs("CASE WHEN state = 'pending' THEN {$concat} ELSE NULL END");

            $table->unique('pending_guard', 'instances_pending_unique');

            $table->foreign('workflow_id')
                ->references('id')
                ->on($prefix.'workflows')
                ->restrictOnDelete();

            $table->index(['tenant_id', 'state']);
            $table->index(['approvable_type', 'approvable_id']);
            $table->index('current_step_id');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'instances');
    }
};
