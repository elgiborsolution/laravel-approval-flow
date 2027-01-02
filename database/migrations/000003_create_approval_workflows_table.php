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

        Schema::create($prefix.'workflows', function (Blueprint $table) use ($sentinelTenant) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('slug');
            $table->string('name');
            $table->text('description')->nullable();

            // Versioning: draft → active → retired
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->unsignedInteger('version')->default(1);

            // Rejection behavior
            $table->enum('rejection_target', ['draft', 'previous_step', 'specific_step'])->default('draft');
            $table->uuid('rejection_step_id')->nullable(); // Only for 'specific_step'

            // Sentinel column
            $table->string('tenant_key')->storedAs("COALESCE(tenant_id, '{$sentinelTenant}')");

            $table->timestamps();

            // Only one active version per (tenant, slug) at a time — enforced at DB level
            $table->index(['tenant_key', 'slug', 'status'], 'workflows_active_version_idx');
            $table->index(['tenant_id', 'status']);
        });

        // Enforce single active version at DB level
        $driver = Schema::getConnection()->getDriverName();
        $prefix = Schema::getConnection()->getTablePrefix().$prefix; // raw SQL below needs the connection's table prefix

        if ($driver === 'pgsql') {
            // PostgreSQL: partial unique index (most elegant)
            DB::unprepared("
                CREATE UNIQUE INDEX {$prefix}workflows_single_active
                ON {$prefix}workflows (tenant_key, slug)
                WHERE status = 'active'
            ");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            // MySQL: BEFORE INSERT/UPDATE trigger to enforce single-active invariant
            DB::unprepared("
                CREATE TRIGGER {$prefix}workflows_single_active_insert
                BEFORE INSERT ON {$prefix}workflows
                FOR EACH ROW
                BEGIN
                    IF NEW.status = 'active' THEN
                        IF EXISTS (
                            SELECT 1 FROM {$prefix}workflows
                            WHERE tenant_key = NEW.tenant_key
                              AND slug = NEW.slug
                              AND status = 'active'
                              AND id != NEW.id
                        ) THEN
                            SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Only one active workflow version allowed per tenant+slug';
                        END IF;
                    END IF;
                END
            ");

            DB::unprepared("
                CREATE TRIGGER {$prefix}workflows_single_active_update
                BEFORE UPDATE ON {$prefix}workflows
                FOR EACH ROW
                BEGIN
                    IF NEW.status = 'active' THEN
                        IF EXISTS (
                            SELECT 1 FROM {$prefix}workflows
                            WHERE tenant_key = NEW.tenant_key
                              AND slug = NEW.slug
                              AND status = 'active'
                              AND id != NEW.id
                        ) THEN
                            SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Only one active workflow version allowed per tenant+slug';
                        END IF;
                    END IF;
                END
            ");
        }
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        Schema::dropIfExists($prefix.'workflows');
    }
};
