<?php

namespace ESolution\ApprovalFlow\Contracts;

interface TenantConnectionResolver
{
    /**
     * Get the database connection name for a given tenant.
     *
     * @param  string|null  $tenantId  The tenant identifier
     * @return string The database connection name to use
     */
    public function resolveConnection(?string $tenantId): string;
}
