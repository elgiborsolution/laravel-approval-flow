<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        Schema::create($prefix.'challenges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();

            // Actor (who is being challenged)
            $table->string('actor_type');
            $table->string('actor_id');

            // Payload binding (prevents challenge reuse against different actions)
            $table->string('payload_hash', 64);

            // State
            $table->boolean('is_used')->default(false);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(3);

            // Timing
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();

            $table->timestamps();

            $table->index(['actor_type', 'actor_id', 'is_used']);
            $table->index('expires_at');
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'challenges');
    }
};
