<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migration 000017 on a connection with a long table prefix: the `returned` state is allowed and the
 * check still rejects unknown states (Postgres names the check itself and truncates it to 63 bytes).
 */
class MigrationStatesTest extends TestCase
{
    private const PREFIX = 'p_a_very_long_tenant_db_prefix_ab_cd_'; // instances table + _state_check > 63 chars

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.prefixed' => ['prefix' => self::PREFIX] + config('database.connections.testing')]);
    }

    protected function tearDown(): void
    {
        foreach (['tasks', 'instances', 'workflow_steps', 'workflows'] as $name) {
            Schema::connection('prefixed')->dropIfExists('approval_'.$name);
        }
        DB::purge('prefixed');
        parent::tearDown();
    }

    public function test_returned_state_is_allowed_on_prefixed_tables(): void
    {
        if (config('database.connections.testing.database') === ':memory:') {
            config(['database.connections.prefixed.database' => ':memory:']); // its own in-memory database
        }
        $schema = Schema::connection('prefixed');
        foreach (['tasks', 'instances', 'workflow_steps', 'workflows'] as $name) {
            $schema->dropIfExists('approval_'.$name);
        }
        $schema->create('approval_workflows', fn (Blueprint $t) => $t->string('id')->primary());
        $schema->create('approval_workflow_steps', fn (Blueprint $t) => $t->string('id')->primary());
        $schema->create('approval_instances', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->enum('state', ['pending', 'approved', 'rejected', 'cancelled', 'expired'])->default('pending');
        });
        $schema->create('approval_tasks', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->enum('state', ['pending', 'approved', 'rejected', 'delegated', 'expired', 'auto_approved'])->default('pending');
        });

        $migration = require __DIR__.'/../../database/migrations/000017_add_registration_workflow_columns.php';
        DB::usingConnection('prefixed', fn () => $migration->up());
        DB::usingConnection('prefixed', fn () => $migration->up()); // rerun-safe

        $db = DB::connection('prefixed');
        $db->table('approval_instances')->insert(['id' => 'i1', 'state' => 'returned']);
        $db->table('approval_tasks')->insert(['id' => 't1', 'state' => 'returned']);
        $this->assertSame('returned', $db->table('approval_instances')->value('state'));
        $this->assertTrue($schema->hasColumn('approval_workflow_steps', 'options'));

        $this->expectException(QueryException::class);
        $db->table('approval_instances')->insert(['id' => 'i2', 'state' => 'bogus']);
    }
}
