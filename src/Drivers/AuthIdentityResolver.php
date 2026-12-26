<?php

namespace ESolution\ApprovalFlow\Drivers;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use Illuminate\Support\Facades\Auth;

/**
 * Default identity resolver: the actor is the authenticated user (any guard), the tenant comes from
 * laravel-support's TenantResolver::current() (config/elgibor.php `tenancy`):
 * runAs() tenant (jobs) → a tenant named by X-Tenant / {tenantId} on package routes, used only when
 * the user may access it (Gate `elgibor.tenant-access`, else the user attribute) → trusted request
 * attribute → initialized stancl tenant → the user's attribute → null (system).
 *
 * SECURITY: a header naming another tenant is refused with 403 (AuthorizationException), never
 * silently used or ignored.
 */
class AuthIdentityResolver implements IdentityResolver
{
    public function getActorType(): string
    {
        return 'user';
    }

    public function getActorId(): string
    {
        $user = Auth::user();

        return $user ? (string) $user->getAuthIdentifier() : 'system';
    }

    public function getTenantId(): ?string
    {
        // Resolved per call: TenantResolver is scoped (per request/job, holds runAs() state); this class is a singleton.
        return app(TenantResolver::class)->current();
    }
}
