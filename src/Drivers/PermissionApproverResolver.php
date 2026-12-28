<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Key `permission`: users of the tenant holding a 3-segment ability. The ability is
 * resolver_params.permission, else the step's `permission` option.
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
            return ApprovalFlow::toApprovers($callback($permission, $tenantId));
        }

        $userModel = config('auth.providers.users.model', 'App\\Models\\User');
        if (! is_string($userModel) || ! class_exists($userModel)) {
            return [];
        }
        $user = new $userModel;
        $tenantColumn = (string) config('elgibor.tenancy.user_attribute', 'tenant_id');
        $tenantScoped = Schema::connection($user->getConnectionName())->hasColumn($user->getTable(), $tenantColumn);

        // shortcut: asks the Gate per user of the tenant (streamed by id); register resolvePermissionHoldersUsing() with an indexed query for large tenants.
        $refs = [];
        $userModel::query()
            ->when($tenantScoped, fn ($q) => $tenantId === null ? $q->whereNull($tenantColumn) : $q->where($tenantColumn, $tenantId))
            ->lazyById(500)
            ->each(function ($u) use ($permission, &$refs) {
                if (Gate::forUser($u)->allows($permission)) {
                    $refs[] = ['type' => 'user', 'id' => (string) $u->getKey()];
                }
            });

        return $refs;
    }
}
