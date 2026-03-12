<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'workflow_steps', function (Blueprint $table) use ($prefix) {
            $table->uuid('id')->primary();
            $table->uuid('workflow_id');
            $table->unsignedInteger('order');
            $table->string('name');
            $table->text('description')->nullable();

            // Approver resolution
            $table->string('resolver_key'); // e.g., 'role', 'permission', 'user', 'dynamic'
            $table->json('resolver_params')->nullable(); // Passed to the resolver

            // Step behavior
            $table->enum('approval_type', ['any', 'all'])->default('any'); // Any one approver or all
            $table->boolean('can_delegate')->default(true);

            $table->timestamps();

            $table->foreign('workflow_id')
                ->references('id')
                ->on($prefix.'workflows')
                ->cascadeOnDelete();

            $table->unique(['workflow_id', 'order'], 'steps_workflow_order_unique');
            $table->index('workflow_id');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'workflow_steps');
    }
};
