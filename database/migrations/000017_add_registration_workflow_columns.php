<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.1: workflow/step options (checklist, per-step permission, required reasons, return/resubmit),
 * and the `returned` instance/task state. Rerun-safe.
 */
return new class extends Migration
{
    private const INSTANCE_STATES = ['pending', 'approved', 'rejected', 'cancelled', 'expired', 'returned'];

    private const TASK_STATES = ['pending', 'approved', 'rejected', 'delegated', 'expired', 'auto_approved', 'returned'];

    public function up(): void
    {
        $prefix = config('approval-flow.table_prefix', 'approval_');

        foreach (['workflows', 'workflow_steps'] as $name) {
            if (! Schema::hasColumn($prefix.$name, 'options')) {
                Schema::table($prefix.$name, fn (Blueprint $t) => $t->json('options')->nullable());
            }
        }

        $this->allowStates($prefix.'instances', self::INSTANCE_STATES);
        $this->allowStates($prefix.'tasks', self::TASK_STATES);
    }

    public function down(): void
    {
        // Values already written as 'returned' would violate the old constraint, so the state lists stay widened.
        $prefix = config('approval-flow.table_prefix', 'approval_');
        foreach (['workflows', 'workflow_steps'] as $name) {
            if (Schema::hasColumn($prefix.$name, 'options')) {
                Schema::table($prefix.$name, fn (Blueprint $t) => $t->dropColumn('options'));
            }
        }
    }

    /** @param  list<string>  $states */
    private function allowStates(string $table, array $states): void
    {
        $list = "'".implode("','", $states)."'";

        match (Schema::getConnection()->getDriverName()) {
            'mysql', 'mariadb' => DB::statement("ALTER TABLE {$table} MODIFY state ENUM({$list}) NOT NULL DEFAULT 'pending'"),
            'pgsql' => DB::unprepared("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_state_check;
                ALTER TABLE {$table} ADD CONSTRAINT {$table}_state_check CHECK (state IN ({$list}))"),
            'sqlite' => $this->widenSqliteCheck($table, $list),
            default => null, // sqlsrv etc.: enum is a plain string column with a named check; adjust manually
        };
    }

    /**
     * SQLite cannot alter a CHECK constraint; rewriting the stored CREATE TABLE text is the documented
     * way (https://sqlite.org/lang_altertable.html#otheralter, step "writable_schema") and keeps
     * generated columns, indexes and data untouched.
     */
    private function widenSqliteCheck(string $table, string $list): void
    {
        $sql = DB::selectOne("select sql from sqlite_master where type = 'table' and name = ?", [$table])->sql ?? '';
        $widened = preg_replace('/check \("state" in \([^)]*\)\)/i', "check (\"state\" in ({$list}))", $sql, 1);
        if ($widened === null || $widened === $sql) {
            return;
        }

        $version = (int) DB::selectOne('PRAGMA schema_version')->schema_version;
        DB::statement('PRAGMA writable_schema = ON');
        DB::update("update sqlite_master set sql = ? where type = 'table' and name = ?", [$widened, $table]);
        DB::statement('PRAGMA schema_version = '.($version + 1));
        DB::statement('PRAGMA writable_schema = OFF');
    }
};
