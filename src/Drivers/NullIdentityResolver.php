<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;

/**
 * No-op identity resolver for applications without user/tenant context.
 * Used as default binding when no custom resolver is configured.
 */
class NullIdentityResolver implements IdentityResolver
{
    public function getActorType(): string
    {
        return 'system';
    }

    public function getActorId(): string
    {
        return 'system';
    }

    public function getTenantId(): ?string
    {
        return null;
    }
}
