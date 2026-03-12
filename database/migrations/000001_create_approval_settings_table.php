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
        $sentinelModule = config('approval-flow.sentinel_module', '__GLOBAL__');

        Schema::create($prefix.'settings', function (Blueprint $table) use ($sentinelTenant, $sentinelModule) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('module')->nullable();
            $table->string('setting_key');
            $table->text('setting_value');

            // Sentinel-normalized generated columns for null-safe uniqueness
            $table->string('tenant_key')->storedAs("COALESCE(tenant_id, '{$sentinelTenant}')");
            $table->string('module_key')->storedAs("COALESCE(module, '{$sentinelModule}')");

            $table->timestamps();

            $table->unique(['tenant_key', 'module_key', 'setting_key'], 'settings_tenant_module_key_unique');
            $table->index('tenant_id');
            $table->index('module');
        });
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'settings');
    }
};
