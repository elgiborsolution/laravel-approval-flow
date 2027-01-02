<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Facades\DB;

/**
 * Raw trigger/index SQL in the migrations must use the connection table prefix plus the package
 * prefix (`es_` + `af_`), like the schema builder does. Checked with pretend(), so no server is needed.
 */
class MigrationTablePrefixTest extends TestCase
{
    private const MIGRATIONS = [
        '000002_create_approval_rules_table',
        '000003_create_approval_workflows_table',
        '000007_create_approval_logs_table',
        '000015_fix_approval_logs_pgsql_trigger',
    ];

    public static function drivers(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('drivers')]
    public function test_raw_sql_uses_the_connection_prefix(string $driver): void
    {
        config([
            'approval-flow.table_prefix' => 'af_',
            'database.connections.prefixed' => ['prefix' => 'es_', 'host' => '127.0.0.1', 'database' => 'unused']
                + config("database.connections.{$driver}"),
        ]);

        $sql = $this->pretendMigrations(fn ($m) => $m->up())->merge($this->pretendMigrations(fn ($m) => $m->down()));
        $raw = $sql->filter(fn ($q) => preg_match('/\b(TRIGGER|FUNCTION|RULE|POLICY|UNIQUE INDEX|ROW LEVEL)\b/', $q));

        $this->assertNotEmpty($raw);
        foreach ($raw as $query) {
            $this->assertDoesNotMatchRegularExpression('/(?<![\w"`])af_/', $query, "unprefixed table in: {$query}");
        }
        $this->assertTrue($raw->contains(fn ($q) => str_contains($q, 'es_af_logs')));
        $this->assertTrue($raw->contains(fn ($q) => str_contains($q, 'es_af_rules')));
        $this->assertTrue($raw->contains(fn ($q) => str_contains($q, 'es_af_workflows')));
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    private function pretendMigrations(callable $run): \Illuminate\Support\Collection
    {
        $db = DB::connection('prefixed');

        return collect($db->pretend(fn () => DB::usingConnection('prefixed', function () use ($run) {
            foreach (self::MIGRATIONS as $name) {
                $run(require __DIR__."/../../database/migrations/{$name}.php");
            }
        })))->pluck('query');
    }
}
