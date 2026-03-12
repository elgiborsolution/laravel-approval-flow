<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'sla_rules', function (Blueprint $table) use ($prefix) {
            $table->uuid('id')->primary();
            $table->uuid('step_id');

            // SLA timing
            $table->unsignedInteger('duration_hours');

            // Action to take on breach (allowlisted key, not FQCN)
            $table->string('action_key');
            $table->json('action_params')->nullable();

            // Priority (lower = executed first)
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->foreign('step_id')
                ->references('id')
                ->on($prefix.'workflow_steps')
                ->cascadeOnDelete();

            $table->index(['step_id', 'is_active']);
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'sla_rules');
    }
};
