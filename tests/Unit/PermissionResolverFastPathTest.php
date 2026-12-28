<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ElgiborSolution\Authentication\Traits\HasCustomRole;
use ESolution\ApprovalFlow\Drivers\PermissionApproverResolver;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;

if (! trait_exists(HasCustomRole::class)) {
    require_once __DIR__.'/../Support/laravel-auth-stub.php';
}

/** Only an undefined table/column (SQLSTATE 42xxx) in the laravel-auth fast path falls back to the scan. */
class PermissionResolverFastPathTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auth.providers.users.model', FastPathUser::class);
    }

    private function resolveWhenFastPathThrows(\Throwable $e): array
    {
        return (new ThrowingFastPathResolver($e))->resolve(['permission' => 'A.B.C'], 't1');
    }

    private static function queryException(string $sqlState): QueryException
    {
        $pdo = new \PDOException('driver error');
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($pdo, $sqlState);

        return new QueryException('testing', 'select 1', [], $pdo);
    }

    public function test_undefined_table_or_column_falls_back_to_the_scan(): void
    {
        foreach (['42S02', '42S22', '42P01', '42703'] as $state) {
            $this->assertSame([['type' => 'user', 'id' => 'scanned']], $this->resolveWhenFastPathThrows(self::queryException($state)), $state);
        }
    }

    public function test_a_deadlock_is_rethrown(): void
    {
        $this->expectException(DeadlockException::class);
        $this->resolveWhenFastPathThrows(new DeadlockException('Deadlock found', 1213));
    }

    public function test_a_serialization_failure_inside_the_callers_transaction_is_rethrown_as_a_deadlock(): void
    {
        $this->expectException(DeadlockException::class); // Laravel converts 40001 in a nested transaction
        $this->resolveWhenFastPathThrows(self::queryException('40001'));
    }

    public function test_other_query_errors_are_rethrown(): void
    {
        $this->expectException(QueryException::class);
        $this->resolveWhenFastPathThrows(self::queryException('23000'));
    }

    public function test_non_query_errors_are_rethrown(): void
    {
        $this->expectException(\LogicException::class);
        $this->resolveWhenFastPathThrows(new \LogicException('bug'));
    }
}

class FastPathUser extends User
{
    use HasCustomRole;

    protected $table = 'rbac_users';

    public function role(): BelongsTo
    {
        return $this->belongsTo(FastPathRole::class, 'roles_id');
    }
}

class FastPathRole extends Model
{
    protected $table = 'rbac_roles';

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(FastPathRole::class, 'rbac_role_permissions', 'roles_id', 'permissions_id');
    }
}

class ThrowingFastPathResolver extends PermissionApproverResolver
{
    private int $calls = 0;

    public function __construct(private \Throwable $fastPathError) {}

    protected function collect(Builder $candidates, Model $model, string $permission, ?string $tenantId): array
    {
        if ($this->calls++ === 0) {
            throw $this->fastPathError; // the fast path is the first collect()
        }

        return [['type' => 'user', 'id' => 'scanned']];
    }
}
