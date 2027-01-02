<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Postgres: the logs immutability trigger compared json columns with
 * IS DISTINCT FROM, which has no json operator, so every allowed update
 * (batch_id / anchor_ref) failed. Compare metadata as text instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        // raw SQL below needs the connection's table prefix (same name as 000007 created)
        $table = Schema::getConnection()->getTablePrefix().config('approval-flow.table_prefix', 'approval_').'logs';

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
                   OR NEW.metadata::text IS DISTINCT FROM OLD.metadata::text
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
    }

    public function down(): void
    {
        // Keeping the fixed function is harmless.
    }
};
