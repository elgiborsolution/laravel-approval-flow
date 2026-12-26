<?php

namespace ESolution\ApprovalFlow\Http\Middleware;

use Closure;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces that tenant context is present on requests.
 *
 * Applicable to both admin and public API routes (configurable separately):
 * - Admin routes: 'approval-flow.routes.admin_require_tenant' (default: true)
 * - Public routes: 'approval-flow.routes.api_require_tenant' (default: true)
 *
 * Without this middleware, tenant-scoped queries silently degrade to
 * system-level (null tenant_id), creating data isolation gaps in SaaS.
 *
 * Tenant is resolved by the IdentityResolver (default: laravel-support TenantResolver);
 * a raw X-Tenant header is never trusted on its own.
 */
class RequireTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = app(IdentityResolver::class)->getTenantId();

        if (empty($tenantId)) {
            if (ApiResponse::enabled()) {
                throw new AuthorizationException('This endpoint requires a tenant, and none could be resolved for the authenticated user.');
            }

            return response()->json([
                'error' => 'Tenant context required',
                'message' => 'This endpoint requires a tenant, and none could be resolved for the authenticated user.',
            ], 403);
        }

        return $next($request);
    }
}
