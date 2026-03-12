<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'retention_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('module')->nullable();

            $table->unsignedInteger('retain_logs_days')->default(365);
            $table->unsignedInteger('retain_instances_days')->default(365);

            // Legal hold: prevents deletion regardless of retention rules
            $table->boolean('legal_hold')->default(false);
            $table->text('legal_hold_reason')->nullable();

            $table->timestamps();

            $table->index(['tenant_id', 'module']);
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'retention_policies');
    }
};
