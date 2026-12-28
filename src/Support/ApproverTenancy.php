<?php

namespace ESolution\ApprovalFlow\Support;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Tenant checks for resolved approvers.
 *
 * filter(): applied to every resolver's output. Drops only approvers positively in another tenant (an
 * existing user whose TenantResolver::forUser() is set, differs from the request's tenant, and whom
 * TenantResolver::allows() does not let in). Non-user refs, unknown users and users whose tenant
 * cannot be resolved are kept as in 2.0; acting is still guarded by the tenant boundary.
 *
 * strict(): for 2.1 resolvers (superior callback): only existing users of the tenant are kept.
 */
final class ApproverTenancy
{
    /**
     * @param  array<int, array{type: string, id: string}>  $approvers
     * @return list<array{type: string, id: string}>
     */
    public static function filter(array $approvers, ?string $tenantId): array
    {
        return self::keep($approvers, $tenantId, fn (?Authenticatable $user, TenantResolver $tenancy) => $user === null
            || ($tenant = $tenancy->forUser($user)) === null || $tenant === $tenantId || $tenancy->allows($user, $tenantId));
    }

    /**
     * @param  array<int, array{type: string, id: string}>  $approvers
     * @return list<array{type: string, id: string}>
     */
    public static function strict(array $approvers, ?string $tenantId): array
    {
        return self::keep(array_values(array_filter($approvers, fn ($a) => $a['type'] === 'user')), $tenantId,
            fn (?Authenticatable $user, TenantResolver $tenancy) => $user !== null && $tenancy->forUser($user) === $tenantId);
    }

    /**
     * @param  array<int, array{type: string, id: string}>  $approvers
     * @param  callable(?Authenticatable, TenantResolver): bool  $keepUser
     * @return list<array{type: string, id: string}>
     */
    private static function keep(array $approvers, ?string $tenantId, callable $keepUser): array
    {
        if ($tenantId === null) {
            return array_values($approvers);
        }
        $ids = array_values(array_unique(array_map(fn ($a) => (string) $a['id'], array_filter($approvers, fn ($a) => $a['type'] === 'user'))));
        $users = self::users($ids);
        $tenancy = app(TenantResolver::class);

        return array_values(array_filter($approvers, fn ($a) => $a['type'] !== 'user' || $keepUser($users[(string) $a['id']] ?? null, $tenancy)));
    }

    /** Whether the existing user is positively outside the tenant (filter()'s drop rule). */
    public static function isForeign(Authenticatable $user, string $tenantId): bool
    {
        $tenancy = app(TenantResolver::class);
        $tenant = $tenancy->forUser($user);

        return $tenant !== null && $tenant !== $tenantId && ! $tenancy->allows($user, $tenantId);
    }

    /**
     * Users of the default guard's provider, keyed by identifier (one query for Eloquent providers).
     *
     * @param  list<string>  $ids
     * @return array<string, Authenticatable>
     */
    public static function users(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $provider = Auth::createUserProvider(config('auth.guards.'.config('auth.defaults.guard').'.provider', 'users'));
        if ($provider instanceof EloquentUserProvider) {
            /** @var Model&Authenticatable $model */
            $model = $provider->createModel();

            return $model->newQuery()->whereIn($model->getKeyName(), $ids)->get()
                ->keyBy(fn ($u) => (string) $u->getKey())->all();
        }
        $users = [];
        foreach ($ids as $id) {
            if ($user = $provider?->retrieveById($id)) {
                $users[$id] = $user;
            }
        }

        return $users;
    }
}
