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
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Key `permission`: users of the request's tenant (TenantResolver::forUser()) holding a 3-segment
 * ability. The ability is resolver_params.permission, else the step's `permission` option.
 *
 * Candidates, cheapest first: the app hook (ApprovalFlow::resolvePermissionHoldersUsing()), a
 * spatie/laravel-permission style `permission()` query scope, a laravel-authentication style
 * role()->permissions() relation; otherwise every user. Candidates are then checked with
 * TenantResolver::forUser() and the Gate, so a fast path can narrow but never widen the result.
 */
class PermissionApproverResolver implements ContextAwareApproverResolver
{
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
        $candidates = $this->candidates($model, $permission);
        if ($candidates === null) {
            return [];
        }

        $tenancy = app(TenantResolver::class);
        $refs = [];
        $candidates->lazyById(500, $model->getKeyName())->each(function (Model $user) use ($permission, $tenantId, $tenancy, &$refs) {
            if ($user instanceof Authenticatable && $tenancy->forUser($user) === $tenantId && Gate::forUser($user)->allows($permission)) {
                $refs[] = ['type' => 'user', 'id' => (string) $user->getKey()];
            }
        });

        return $refs;
    }

    /**
     * Narrowest candidate query available without a hard dependency. Null: nobody can hold it.
     *
     * @return Builder<Model>|null
     */
    protected function candidates(Model $model, string $permission): ?Builder
    {
        $query = $model->newQuery();

        if (method_exists($model, 'scopePermission')) { // spatie/laravel-permission HasPermissions
            try {
                return $query->scopes(['permission' => [$permission]]);
            } catch (\Throwable) {
                return null; // e.g. PermissionDoesNotExist
            }
        }

        if (method_exists($model, 'hasPermissionTo') && method_exists($model, 'role')) { // laravel-authentication HasCustomRole
            $role = $model->role();
            if ($role instanceof Relation && method_exists($role->getRelated(), 'permissions')) {
                return $query->whereHas('role.permissions', fn ($q) => $q->where($q->getModel()->qualifyColumn('name'), $permission));
            }
        }

        // shortcut: no permission index known, so every user is checked with the Gate (streamed by id); register resolvePermissionHoldersUsing() for large user tables.
        return $query;
    }
}
