<?php

namespace ESolution\ApprovalFlow\Contracts;

interface ApproverResolver
{
    /**
     * Resolve the list of approvers for a given step.
     *
     * @param  array  $params  Resolver-specific parameters (from workflow step)
     * @param  string|null  $tenantId  Current tenant context
     * @return array<int, array{type: string, id: string}> List of approver refs
     */
    public function resolve(array $params, ?string $tenantId = null): array;
}
