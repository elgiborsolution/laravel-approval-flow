<?php

namespace ESolution\ApprovalFlow\Tests\Support;

use ESolution\ApprovalFlow\Contracts\ApproverResolver;

/** resolver_params.users => user approvers (concurrency fixtures; autoloadable by worker processes). */
class ListResolver implements ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return array_map(fn ($u) => ['type' => 'user', 'id' => $u], $params['users'] ?? []);
    }
}
