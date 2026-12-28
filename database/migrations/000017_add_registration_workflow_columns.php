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
        $connection = Schema::getConnection();
        $prefixed = $connection->getTablePrefix().$table; // raw SQL below needs the connection's table prefix
        $list = "'".implode("','", $states)."'";

        match ($connection->getDriverName()) {
            'mysql', 'mariadb' => DB::statement("ALTER TABLE `{$prefixed}` MODIFY `state` ENUM({$list}) NOT NULL DEFAULT 'pending'"),
            'pgsql' => $this->replacePgsqlCheck($prefixed, $list),
            'sqlite' => $this->widenSqliteCheck($prefixed, $list),
            default => null, // sqlsrv etc.: enum is a plain string column with a named check; adjust manually
        };
    }

    /**
     * Postgres names the inline enum check itself (`<table>_state_check`, shortened to 63 bytes for long
     * prefixed tables), so look the constraint up instead of guessing its name. pg_get_constraintdef()
     * prints the column as `(state)::text` (quoted only when needed), not as a substring of another name.
     */
    private function replacePgsqlCheck(string $table, string $list): void
    {
        $names = DB::select(
            "select conname from pg_constraint where conrelid = to_regclass(?) and contype = 'c' and (pg_get_constraintdef(oid) like '%(state)::%' or pg_get_constraintdef(oid) like '%\"state\"%')",
            [$table]
        );
        foreach ($names as $row) {
            DB::statement('ALTER TABLE "'.$table.'" DROP CONSTRAINT "'.$row->conname.'"');
        }
        $name = substr($table, 0, 63 - strlen('_state_check')).'_state_check';
        DB::statement('ALTER TABLE "'.$table.'" ADD CONSTRAINT "'.$name.'" CHECK (state IN ('.$list.'))');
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
        try {
            DB::statement('PRAGMA writable_schema = ON');
            DB::update("update sqlite_master set sql = ? where type = 'table' and name = ?", [$widened, $table]);
            DB::statement('PRAGMA schema_version = '.($version + 1)); // makes SQLite reparse the schema
        } catch (Throwable $e) {
            throw new RuntimeException(
                "Cannot widen the state check of {$table}: this SQLite build refuses schema edits (SQLITE_DBCONFIG_DEFENSIVE). "
                ."Rebuild the table with the states {$list}, or migrate on a connection without the defensive flag.",
                0,
                $e
            );
        } finally {
            DB::statement('PRAGMA writable_schema = OFF');
        }
    }
};
