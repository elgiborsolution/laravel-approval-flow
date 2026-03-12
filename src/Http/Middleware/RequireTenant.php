<?php

namespace ESolution\ApprovalFlow\Http\Middleware;

use Closure;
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
 * Tenant is resolved from the X-Tenant header. In production,
 * the IdentityResolver validates header against the authenticated user's
 * actual tenant membership, preventing header spoofing.
 */
class RequireTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $request->header('X-Tenant');

        if (empty($tenantId)) {
            return response()->json([
                'error' => 'Tenant context required',
                'message' => 'This endpoint requires tenant context. Include a valid X-Tenant header.',
            ], 403);
        }

        return $next($request);
    }
}
