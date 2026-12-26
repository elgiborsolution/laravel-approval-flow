<?php

namespace ESolution\ApprovalFlow\Http\Middleware;

use Closure;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Drivers\NullIdentityResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures the request has an authenticated identity via the configured IdentityResolver.
 *
 * This is the package's defense-in-depth guard. Even if the host app forgets to
 * add auth:sanctum (or equivalent) middleware, this middleware prevents anonymous
 * access to state-changing approval operations.
 *
 * The middleware checks that:
 * 1. An IdentityResolver is bound and not the NullIdentityResolver
 * 2. The resolved actor is not an anonymous/system fallback
 *
 * To bypass (e.g. for service-to-service calls), set config:
 *   'approval-flow.routes.require_identity' => false
 */
class EnsureAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('approval-flow.routes.require_identity', true)) {
            return $next($request);
        }

        /** @var IdentityResolver $resolver */
        $resolver = app(IdentityResolver::class);

        // Reject if NullIdentityResolver (no identity configured at all)
        if ($resolver instanceof NullIdentityResolver) {
            return $this->unauthorizedResponse(
                'Approval flow endpoints require an authenticated identity. '
                .'Configure an IdentityResolver or add auth middleware to your route config.'
            );
        }

        // Even with a non-null resolver, check that the resolved actor is actually
        // authenticated. AuthIdentityResolver (and similar) return 'system' as
        // actorId when Auth::user() is null — that means the user is anonymous.
        $actorId = $resolver->getActorId();
        if ($actorId === 'system' || $actorId === '') {
            return $this->unauthorizedResponse(
                'Authentication required. The identity resolver could not determine your identity.'
            );
        }

        return $next($request);
    }

    protected function unauthorizedResponse(string $message): Response
    {
        if (ApiResponse::enabled()) {
            throw new AuthenticationException($message);
        }

        return response()->json([
            'error' => 'Authentication required',
            'message' => $message,
        ], 401);
    }
}
