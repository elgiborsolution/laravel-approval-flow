<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\ApproverResolver;

class RoleBasedApproverResolver implements ApproverResolver
{
    /**
     * Resolve approvers by role IDs.
     *
     * Expects $params to contain 'role_ids' => [1, 2, 3]
     * Returns users with those roles as approver references.
     *
     * @param  array{role_ids?: array<int|string>}  $params
     * @return array<int, array{type: string, id: string}>
     */
    public function resolve(array $params, ?string $tenantId = null): array
    {
        $roleIds = $params['role_ids'] ?? [];

        if (empty($roleIds)) {
            return [];
        }

        // Default implementation: query users by role
        // This is a basic stub — host apps should override with their user/role model
        $userModel = config('auth.providers.users.model', 'App\\Models\\User');

        if (! class_exists($userModel)) {
            return [];
        }

        $users = $userModel::query()
            ->whereHas('roles', function ($query) use ($roleIds) {
                $query->whereIn('id', $roleIds);
            })
            ->get(['id']);

        return $users->map(fn ($user) => [
            'type' => 'user',
            'id' => (string) $user->id,
        ])->toArray();
    }
}
