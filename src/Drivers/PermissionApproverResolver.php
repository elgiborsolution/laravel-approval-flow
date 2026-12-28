<?php

namespace ESolution\ApprovalFlow\Drivers;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Key `permission`: users of the request's tenant (TenantResolver::forUser()) holding a 3-segment
 * ability. The ability is resolver_params.permission, else the step's `permission` option.
 *
 * Candidates, cheapest first: the app hook (ApprovalFlow::resolvePermissionHoldersUsing()), a
 * spatie/laravel-permission style `permission()` query scope (a missing permission or another guard
 * means nobody), laravel-authentication's HasCustomRole role()->permissions() (an undefined table or
 * column, SQLSTATE 42xxx, falls back to the scan; other errors propagate); otherwise every user. Candidates are then checked with TenantResolver::forUser() and
 * the Gate, so a fast path can narrow but never widen the result: Gate::before super-admins without
 * the permission row are not found by the fast paths.
 */
class PermissionApproverResolver implements ContextAwareApproverResolver
{
    /** elgibor-solution/laravel-authentication (detected by name, not a dependency). */
    private const LARAVEL_AUTH_ROLE_TRAIT = 'ElgiborSolution\\Authentication\\Traits\\HasCustomRole';

    public function resolve(array $params, ?string $tenantId = null): array
    {
        return $this->holders($params['permission'] ?? null, $tenantId);
    }

    public function resolveWithContext(array $params, ApprovalContext $context): array
    {
        return $this->holders($params['permission'] ?? $context->step->permission(), $context->tenantId);
    }

    /** @return list<array{type: string, id: string}> */
    protected function holders(mixed $permission, ?string $tenantId): array
    {
        if (! is_string($permission) || ! preg_match(ApprovalFlow::PERMISSION_PATTERN, $permission)) {
            return [];
        }
        if ($callback = ApprovalFlow::permissionHoldersResolver()) {
            return ApprovalFlow::toApprovers($callback($permission, $tenantId)); // the engine's tenant filter still applies
        }

        $provider = Auth::createUserProvider(config('auth.guards.'.config('auth.defaults.guard').'.provider', 'users'));
        if (! $provider instanceof EloquentUserProvider) {
            return [];
        }
        /** @var Model $model */
        $model = $provider->createModel();

        if (method_exists($model, 'scopePermission')) { // spatie/laravel-permission HasPermissions
            try {
                $query = $model->newQuery()->scopes(['permission' => [$permission]]);
            } catch (\Throwable) {
                return []; // missing permission or another guard: Spatie knows no holder
            }

            return $this->collect($query, $model, $permission, $tenantId);
        }

        if (in_array(self::LARAVEL_AUTH_ROLE_TRAIT, class_uses_recursive($model), true)) {
            try {
                // In a (nested) transaction = savepoint, so a failing query leaves the caller's transaction usable (Postgres).
                return $model->getConnection()->transaction(fn () => $this->collect($model->newQuery()->whereHas('role.permissions',
                    fn ($q) => $q->where($q->getModel()->qualifyColumn('name'), $permission)), $model, $permission, $tenantId));
            } catch (QueryException $e) {
                // Only an undefined table/column (SQLSTATE class 42) falls back. A deadlock (DeadlockException, or a
                // 40001 at the top level) rolled back the caller's transaction and its lock: never continue after it.
                if (! str_starts_with((string) $e->getCode(), '42')) {
                    throw $e;
                }
            }
        }

        // shortcut: no permission index known, so every user is checked with the Gate (streamed by id); register resolvePermissionHoldersUsing() for large user tables.
        return $this->collect($model->newQuery(), $model, $permission, $tenantId);
    }

    /**
     * Candidates that pass TenantResolver::forUser() and the Gate.
     *
     * @param  Builder<Model>  $candidates
     * @return list<array{type: string, id: string}>
     */
    protected function collect(Builder $candidates, Model $model, string $permission, ?string $tenantId): array
    {
        $tenancy = app(TenantResolver::class);
        $refs = [];
        $candidates->lazyById(500, $model->getKeyName())->each(function (Model $user) use ($permission, $tenantId, $tenancy, &$refs) {
            if ($user instanceof Authenticatable && $tenancy->forUser($user) === $tenantId && Gate::forUser($user)->allows($permission)) {
                $refs[] = ['type' => 'user', 'id' => (string) $user->getKey()];
            }
        });

        return $refs;
    }
}
