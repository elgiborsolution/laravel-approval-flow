<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\ApproverResolver;
use Illuminate\Support\Facades\Schema;

class RoleBasedApproverResolver implements ApproverResolver
{
    /**
     * Resolve approvers by role IDs.
     *
     * Expects $params to contain 'role_ids' => [1, 2, 3]. Works with a many-to-many
     * `roles()` relation or a single `role()` relation (laravel-auth: users.roles_id).
     * Users are limited to the tenant when the users table has the configured
     * `tenant_attribute` column.
     *
     * @param  array{role_ids?: array<int|string>}  $params
     * @return array<int, array{type: string, id: string}>
     */
    public function resolve(array $params, ?string $tenantId = null): array
    {
        $roleIds = $params['role_ids'] ?? [];
        $userModel = config('auth.providers.users.model', 'App\\Models\\User');

        if (empty($roleIds) || ! class_exists($userModel)) {
            return [];
        }

        $user = new $userModel;
        $relation = method_exists($user, 'roles') ? 'roles' : (method_exists($user, 'role') ? 'role' : null);
        if (! $relation) {
            return [];
        }

        $tenantColumn = (string) config('approval-flow.tenant_attribute', 'tenant_id');
        $tenantScoped = Schema::connection($user->getConnectionName())->hasColumn($user->getTable(), $tenantColumn);

        return $userModel::query()
            ->whereHas($relation, fn ($q) => $q->whereIn($q->getModel()->getQualifiedKeyName(), $roleIds))
            ->when($tenantScoped, fn ($q) => $tenantId === null ? $q->whereNull($tenantColumn) : $q->where($tenantColumn, $tenantId))
            ->get([$user->getKeyName()])
            ->map(fn ($u) => ['type' => 'user', 'id' => (string) $u->getKey()])
            ->all();
    }
}
