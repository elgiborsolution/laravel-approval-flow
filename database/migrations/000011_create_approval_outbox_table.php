<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'outbox', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();

            // Event reference
            $table->string('event_type');
            $table->json('payload');

            // Delivery state
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(3);
            $table->timestamp('next_retry_at')->nullable();

            // Lease-based claiming (for parallel workers with SKIP LOCKED)
            $table->string('claimed_by')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();

            // Status
            $table->enum('status', ['pending', 'processing', 'delivered', 'failed'])->default('pending');
            $table->text('last_error')->nullable();

            $table->timestamps();

            $table->index(['status', 'next_retry_at']);
            $table->index('tenant_id');
            $table->index('lease_expires_at');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'outbox');
    }
};
