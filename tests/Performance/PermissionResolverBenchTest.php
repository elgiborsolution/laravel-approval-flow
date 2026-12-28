<?php

namespace ESolution\ApprovalFlow\Tests\Performance;

use ESolution\ApprovalFlow\Drivers\PermissionApproverResolver;
use ESolution\ApprovalFlow\Tests\Feature\RbacUser;
use ESolution\ApprovalFlow\Tests\Feature\RegUser;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Not in the default suites. Run: vendor/bin/phpunit tests/Performance (add TEST_DB_DRIVER for MySQL/PG).
 * Prints the time of the `permission` resolver for 20 holders among N users of one tenant:
 * the default Gate scan versus the laravel-authentication role/permission query.
 */
class PermissionResolverBenchTest extends TestCase
{
    public function test_permission_resolver_paths(): void
    {
        require_once __DIR__.'/../Feature/RegistrationWorkflowTest.php';
        $role = DB::table('rbac_roles')->insertGetId([]);
        $perm = DB::table('rbac_permissions')->insertGetId(['name' => 'A.B.C']);
        DB::table('rbac_role_permissions')->insert(['roles_id' => $role, 'permissions_id' => $perm]);
        Gate::before(fn ($user, string $ability) => $ability === 'A.B.C' && str_starts_with((string) $user->getAuthIdentifier(), 'h') ? true : null);

        foreach ([1000, 10000] as $n) {
            DB::table('test_users')->delete();
            DB::table('rbac_users')->delete();
            foreach (array_chunk(range(1, $n), 500) as $chunk) {
                $rows = array_map(fn ($i) => ['id' => ($i <= 20 ? 'h' : 'u').$i, 'tenant_id' => 't1'], $chunk);
                DB::table('test_users')->insert($rows);
                DB::table('rbac_users')->insert(array_map(fn ($r) => $r + ['roles_id' => $r['id'][0] === 'h' ? $role : null], $rows));
            }
            foreach (['Gate scan' => RegUser::class, 'role/permission query' => RbacUser::class] as $label => $model) {
                config(['auth.providers.users.model' => $model]);
                $start = hrtime(true);
                $refs = (new PermissionApproverResolver)->resolve(['permission' => 'A.B.C'], 't1');
                $ms = (hrtime(true) - $start) / 1e6;
                $this->assertCount(20, $refs);
                fwrite(STDERR, sprintf("%-22s %6d users: %8.1f ms\n", $label, $n, $ms));
            }
        }
    }
}
