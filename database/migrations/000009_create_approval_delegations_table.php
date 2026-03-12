<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'delegations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();

            // Delegator (polymorphic)
            $table->string('delegator_type');
            $table->string('delegator_id');

            // Delegate (polymorphic)
            $table->string('delegate_type');
            $table->string('delegate_id');

            // Optional: scope to specific module
            $table->string('module')->nullable();

            // Validity period
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->boolean('is_active')->default(true);

            // Reason (e.g., leave, vacation)
            $table->text('reason')->nullable();

            $table->timestamps();

            $table->index(['delegator_type', 'delegator_id', 'is_active'], 'delegations_delegator_active_idx');
            $table->index(['delegate_type', 'delegate_id']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'delegations');
    }
};
