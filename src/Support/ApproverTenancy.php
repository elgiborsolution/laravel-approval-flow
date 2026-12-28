<?php

namespace ESolution\ApprovalFlow\Support;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Keeps resolved approvers inside the request's tenant, whatever resolver produced them. A tenant
 * request only keeps `user` approvers that exist and whose TenantResolver::forUser() is that tenant;
 * everything else (unknown users, other tenants, users whose tenant cannot be resolved, non-user refs)
 * is dropped. System-level requests (tenant null) are left as they are.
 */
final class ApproverTenancy
{
    /**
     * @param  array<int, array{type: string, id: string}>  $approvers
     * @return list<array{type: string, id: string}>
     */
    public static function filter(array $approvers, ?string $tenantId): array
    {
        if ($tenantId === null) {
            return array_values($approvers);
        }
        $ids = array_values(array_unique(array_map(fn ($a) => (string) $a['id'], array_filter($approvers, fn ($a) => $a['type'] === 'user'))));
        $users = self::users($ids);
        $tenancy = app(TenantResolver::class);

        return array_values(array_filter($approvers, function ($a) use ($users, $tenancy, $tenantId) {
            $user = $a['type'] === 'user' ? ($users[(string) $a['id']] ?? null) : null;

            return $user !== null && $tenancy->forUser($user) === $tenantId;
        }));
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
