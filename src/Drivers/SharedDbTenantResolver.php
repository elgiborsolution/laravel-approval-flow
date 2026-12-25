<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Identity resolver for shared-database multi-tenant architectures.
 *
 * Tenant resolution priority:
 * 1. Authenticated user's tenant_id attribute (source of truth)
 * 2. stancl/tenancy active tenant (framework-level resolution)
 * 3. X-Tenant header ONLY when NO user is authenticated (service-to-service)
 * 4. null (system-level context)
 *
 * SECURITY:
 * - The X-Tenant header is NEVER blindly trusted.
 * - If the user has a tenant_id, it MUST match the header value.
 * - If the user is authenticated but has NO tenant_id attribute, the header
 *   is IGNORED to prevent tenant-context spoofing. Only stancl/tenancy is
 *   checked in this case.
 * - The header is ONLY accepted when the request is fully unauthenticated
 *   (service-to-service calls with pre-validated tokens).
 */
class SharedDbTenantResolver implements IdentityResolver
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
        $user = Auth::user();
        $headerTenantId = request()->header('X-Tenant');

        $attribute = (string) config('approval-flow.tenant_attribute', 'tenant_id');

        // ── Path A: Authenticated user WITH tenant attribute ──
        if ($user && isset($user->{$attribute})) {
            $userTenantId = (string) $user->{$attribute};

            // If X-Tenant header is provided, it MUST match the user's tenant.
            // This prevents spoofing: a user in tenant A cannot send X-Tenant: B
            if ($headerTenantId !== null && $headerTenantId !== '' && $headerTenantId !== $userTenantId) {
                Log::warning('ApprovalFlow: X-Tenant header mismatch — ignored', [
                    'header' => $headerTenantId,
                    'user_tenant' => $userTenantId,
                    'user_id' => $user->getAuthIdentifier(),
                ]);
            }

            return $userTenantId;
        }

        // ── Path B: Authenticated user WITHOUT tenant_id attribute ──
        // SECURITY: Do NOT trust X-Tenant header here. The user is authenticated
        // but has no tenant_id, meaning the host app hasn't assigned them a
        // tenant. Letting the header through would allow tenant-context spoofing.
        if ($user) {
            // Check stancl/tenancy as a framework-level resolution
            if (function_exists('tenant') && tenant()) {
                return (string) tenant()->getTenantKey();
            }

            // Log a warning if X-Tenant was sent but ignored for an authenticated
            // user without tenant_id — this helps operators detect spoofing attempts.
            if ($headerTenantId !== null && $headerTenantId !== '') {
                Log::warning('ApprovalFlow: X-Tenant header ignored for authenticated user without tenant_id', [
                    'header' => $headerTenantId,
                    'user_id' => $user->getAuthIdentifier(),
                ]);
            }

            return null;
        }

        // ── Path C: No authenticated user (service-to-service calls) ──
        // Check stancl/tenancy first (framework-level tenant resolution)
        if (function_exists('tenant') && tenant()) {
            return (string) tenant()->getTenantKey();
        }

        // Last resort: trust X-Tenant only when NO user context exists
        // (e.g. service-to-service calls with pre-validated tokens).
        // When require_identity is enabled, EnsureAuthenticated middleware
        // would have already blocked unauthenticated requests.
        if ($headerTenantId !== null && $headerTenantId !== '' && config('approval-flow.trust_tenant_header_without_user', false)) {
            return $headerTenantId;
        }

        return null;
    }
}
