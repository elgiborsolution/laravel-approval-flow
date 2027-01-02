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

        Schema::create($prefix.'logs', function (Blueprint $table) use ($prefix) {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->uuid('instance_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('rule_id')->nullable();

            // Polymorphic references
            $table->string('approvable_type');
            $table->string('approvable_id');

            // Action
            $table->string('action'); // submitted, approved, rejected, delegated, escalated, auto_approved, instant_approved, cancelled

            // Actor (polymorphic)
            $table->string('actor_type');
            $table->string('actor_id');
            $table->string('delegate_from_type')->nullable();
            $table->string('delegate_from_id')->nullable();

            $table->text('comment')->nullable();
            $table->string('status_from');
            $table->string('status_to');

            // Hash chain (tamper-evident)
            $table->string('prev_hash', 64);
            $table->string('entry_hash', 64);

            // Anchoring
            $table->uuid('batch_id')->nullable();
            $table->string('anchor_ref')->nullable();

            // Compliance metadata
            $table->string('request_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->json('metadata')->nullable();

            // Immutable timestamp (no updated_at)
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('instance_id')
                ->references('id')
                ->on($prefix.'instances')
                ->restrictOnDelete();

            $table->index(['instance_id', 'created_at']);
            $table->index('batch_id');
            $table->index('tenant_id');
            $table->index(['approvable_type', 'approvable_id']);
        });

        // Apply DB-specific append-only enforcement; raw SQL needs the connection's table prefix
        $this->applyAppendOnlyEnforcement(Schema::getConnection()->getTablePrefix().$prefix);
    }

    public function down(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');
        $driver = Schema::getConnection()->getDriverName();
        $raw = Schema::getConnection()->getTablePrefix().$prefix; // raw SQL below needs the connection's table prefix

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$raw}logs_no_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$raw}logs_no_delete");
        }

        if ($driver === 'pgsql') {
            DB::unprepared("DROP TRIGGER IF EXISTS {$raw}logs_immutable ON {$raw}logs");
            DB::unprepared("DROP FUNCTION IF EXISTS {$raw}logs_immutable_check()");
            DB::unprepared("DROP RULE IF EXISTS {$raw}logs_no_delete ON {$raw}logs");
        }

        Schema::dropIfExists($prefix.'logs');
    }

    protected function applyAppendOnlyEnforcement(string $prefix): void
    {
        $driver = Schema::getConnection()->getDriverName();

        match ($driver) {
            'mysql', 'mariadb' => $this->applyMySqlTriggers($prefix),
            'pgsql' => $this->applyPostgreSqlEnforcement($prefix),
            default => null, // SQLite + others: app-layer only (non-compliance mode)
        };
    }

    protected function applyMySqlTriggers(string $prefix): void
    {
        $table = $prefix.'logs';

        // Strict allowlist: only batch_id and anchor_ref may be updated
        DB::unprepared("
            CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table}
            FOR EACH ROW
            BEGIN
                IF NOT (NEW.tenant_id        <=> OLD.tenant_id)
                   OR NOT (NEW.instance_id   <=> OLD.instance_id)
                   OR NOT (NEW.task_id       <=> OLD.task_id)
                   OR NOT (NEW.rule_id       <=> OLD.rule_id)
                   OR NEW.approvable_type     != OLD.approvable_type
                   OR NEW.approvable_id       != OLD.approvable_id
                   OR NEW.action              != OLD.action
                   OR NEW.actor_type          != OLD.actor_type
                   OR NEW.actor_id            != OLD.actor_id
                   OR NOT (NEW.delegate_from_type <=> OLD.delegate_from_type)
                   OR NOT (NEW.delegate_from_id   <=> OLD.delegate_from_id)
                   OR NOT (NEW.comment        <=> OLD.comment)
                   OR NEW.status_from         != OLD.status_from
                   OR NEW.status_to           != OLD.status_to
                   OR NEW.prev_hash           != OLD.prev_hash
                   OR NEW.entry_hash          != OLD.entry_hash
                   OR NOT (NEW.request_id     <=> OLD.request_id)
                   OR NOT (NEW.ip_address     <=> OLD.ip_address)
                   OR NOT (NEW.user_agent     <=> OLD.user_agent)
                   OR NOT (NEW.metadata       <=> OLD.metadata)
                   OR NEW.created_at          != OLD.created_at
                THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = '{$table}: only batch_id and anchor_ref may be updated';
                END IF;
            END
        ");

        // Delete only via retention service
        DB::unprepared("
            CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table}
            FOR EACH ROW
            BEGIN
                IF @approval_retention_active IS NULL OR @approval_retention_active != 1 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = '{$table} deletion only via retention service';
                END IF;
            END
        ");
    }

    protected function applyPostgreSqlEnforcement(string $prefix): void
    {
        $table = $prefix.'logs';

        // UPDATE trigger: only batch_id and anchor_ref may change (full column parity with MySQL)
        DB::unprepared("
            CREATE OR REPLACE FUNCTION {$table}_immutable_check() RETURNS TRIGGER AS \$\$
            BEGIN
                IF NEW.tenant_id   IS DISTINCT FROM OLD.tenant_id
                   OR NEW.instance_id     != OLD.instance_id
                   OR NEW.task_id     IS DISTINCT FROM OLD.task_id
                   OR NEW.rule_id     IS DISTINCT FROM OLD.rule_id
                   OR NEW.approvable_type != OLD.approvable_type
                   OR NEW.approvable_id   != OLD.approvable_id
                   OR NEW.action          != OLD.action
                   OR NEW.actor_type      != OLD.actor_type
                   OR NEW.actor_id        != OLD.actor_id
                   OR NEW.delegate_from_type IS DISTINCT FROM OLD.delegate_from_type
                   OR NEW.delegate_from_id   IS DISTINCT FROM OLD.delegate_from_id
                   OR NEW.status_from     != OLD.status_from
                   OR NEW.status_to       != OLD.status_to
                   OR NEW.prev_hash       != OLD.prev_hash
                   OR NEW.entry_hash      != OLD.entry_hash
                   OR NEW.comment     IS DISTINCT FROM OLD.comment
                   OR NEW.metadata    IS DISTINCT FROM OLD.metadata -- json has no '='; replaced by 000015
                   OR NEW.request_id  IS DISTINCT FROM OLD.request_id
                   OR NEW.ip_address  IS DISTINCT FROM OLD.ip_address
                   OR NEW.user_agent  IS DISTINCT FROM OLD.user_agent
                   OR NEW.created_at      != OLD.created_at
                THEN
                    RAISE EXCEPTION '{$table}: only batch_id and anchor_ref may be updated';
                END IF;
                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql
        ");

        DB::unprepared("
            CREATE TRIGGER {$table}_immutable
                BEFORE UPDATE ON {$table}
                FOR EACH ROW
                EXECUTE FUNCTION {$table}_immutable_check()
        ");

        // DELETE rule: only via retention service
        DB::unprepared("
            CREATE RULE {$table}_no_delete AS ON DELETE TO {$table}
                WHERE NOT COALESCE(current_setting('approval.retention_active', true), 'false')::boolean
                DO INSTEAD NOTHING
        ");

        // Enable RLS for SOX/ISO-grade protection (FORCE applies even to table owner)
        DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::unprepared("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

        // INSERT-only policy for application role (append-only)
        DB::unprepared("
            CREATE POLICY {$table}_insert_only ON {$table}
                FOR INSERT
                WITH CHECK (true)
        ");

        // UPDATE policy: only anchoring operations (batch_id / anchor_ref)
        DB::unprepared("
            CREATE POLICY {$table}_update_anchor ON {$table}
                FOR UPDATE
                USING (COALESCE(current_setting('approval.anchoring_active', true), 'false')::boolean)
        ");

        // DELETE policy: only retention service
        DB::unprepared("
            CREATE POLICY {$table}_delete_retention ON {$table}
                FOR DELETE
                USING (COALESCE(current_setting('approval.retention_active', true), 'false')::boolean)
        ");

        // SELECT policy: all authenticated reads allowed
        DB::unprepared("
            CREATE POLICY {$table}_select_all ON {$table}
                FOR SELECT
                USING (true)
        ");
    }
};
