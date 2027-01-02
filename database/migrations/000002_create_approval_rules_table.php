<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        $sentinelTenant = config('approval-flow.sentinel_tenant', '__SYSTEM__');
        $sentinelModule = config('approval-flow.sentinel_module', '__GLOBAL__');

        Schema::create($prefix.'rules', function (Blueprint $table) use ($sentinelTenant, $sentinelModule) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('module');
            $table->string('slug');
            $table->string('name');
            $table->text('description')->nullable();

            // Condition type: action, field, field_detail
            $table->string('condition_type');
            // Conditions JSON: {"action": "create"} or {"field": "amount", "operator": ">", "value": 10000000}
            $table->json('conditions');

            // Links to which workflow to use when this rule matches
            $table->uuid('workflow_id')->nullable();

            // Versioning
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->unsignedInteger('version')->default(1);

            // Priority (lower = checked first)
            $table->unsignedInteger('priority')->default(100);

            // Sentinel columns for null-safe uniqueness
            $table->string('tenant_key')->storedAs("COALESCE(tenant_id, '{$sentinelTenant}')");
            $table->string('module_key')->storedAs("COALESCE(module, '{$sentinelModule}')");

            $table->timestamps();

            // Only one active version per (tenant, module, slug) — enforced at DB level
            $table->index(['tenant_key', 'module_key', 'slug', 'status'], 'rules_active_version_idx');
            $table->index(['tenant_id', 'module', 'status']);
            $table->index('workflow_id');
        });

        // Enforce single active version at DB level
        $driver = Schema::getConnection()->getDriverName();
        $prefix = Schema::getConnection()->getTablePrefix().$prefix; // raw SQL below needs the connection's table prefix

        if ($driver === 'pgsql') {
            DB::unprepared("
                CREATE UNIQUE INDEX {$prefix}rules_single_active
                ON {$prefix}rules (tenant_key, module_key, slug)
                WHERE status = 'active'
            ");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("
                CREATE TRIGGER {$prefix}rules_single_active_insert
                BEFORE INSERT ON {$prefix}rules
                FOR EACH ROW
                BEGIN
                    IF NEW.status = 'active' THEN
                        IF EXISTS (
                            SELECT 1 FROM {$prefix}rules
                            WHERE tenant_key = NEW.tenant_key
                              AND module_key = NEW.module_key
                              AND slug = NEW.slug
                              AND status = 'active'
                              AND id != NEW.id
                        ) THEN
                            SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Only one active rule version allowed per tenant+module+slug';
                        END IF;
                    END IF;
                END
            ");

            DB::unprepared("
                CREATE TRIGGER {$prefix}rules_single_active_update
                BEFORE UPDATE ON {$prefix}rules
                FOR EACH ROW
                BEGIN
                    IF NEW.status = 'active' THEN
                        IF EXISTS (
                            SELECT 1 FROM {$prefix}rules
                            WHERE tenant_key = NEW.tenant_key
                              AND module_key = NEW.module_key
                              AND slug = NEW.slug
                              AND status = 'active'
                              AND id != NEW.id
                        ) THEN
                            SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Only one active rule version allowed per tenant+module+slug';
                        END IF;
                    END IF;
                END
            ");
        }
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'rules');
    }
};
