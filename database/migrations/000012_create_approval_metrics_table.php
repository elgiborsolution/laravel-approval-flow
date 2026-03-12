<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'metrics', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('module')->nullable();

            // Snapshot data
            $table->unsignedInteger('pending_count')->default(0);
            $table->unsignedInteger('approved_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->unsignedInteger('sla_breach_count')->default(0);
            $table->float('avg_approval_latency_hours')->nullable();

            // Period
            $table->string('period_type'); // 'hourly', 'daily'
            $table->timestamp('period_start');
            $table->timestamp('period_end');

            $table->timestamps();

            $table->index(['tenant_id', 'module', 'period_start']);
            $table->index('period_type');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'metrics');
    }
};
