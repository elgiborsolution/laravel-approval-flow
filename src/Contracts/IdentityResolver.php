<?php

namespace ESolution\ApprovalFlow\Contracts;

interface IdentityResolver
{
    /**
     * Get the current actor type (e.g., 'user', 'service', 'system').
     */
    public function getActorType(): string;

    /**
     * Get the current actor ID.
     */
    public function getActorId(): string;

    /**
     * Get the current tenant ID, or null for system-level context.
     */
    public function getTenantId(): ?string;
}
