<?php

namespace ESolution\ApprovalFlow;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * App hooks for 2.1 resolvers and the timeline. Register them in a service provider's boot():
 *
 *   ApprovalFlow::resolveSuperiorUsing(fn (string $requesterId, ?Model $subject, ApprovalContext $ctx) => User::find($requesterId)?->supervisor_id);
 *   ApprovalFlow::resolvePermissionHoldersUsing(fn (string $permission, ?string $tenantId) => [...user ids]);
 *   ApprovalFlow::resolveActorNamesUsing(fn (array $userIds) => User::whereKey($userIds)->pluck('name', 'id')->all());
 */
final class ApprovalFlow
{
    /** 3-segment `Module.Resource.Action` ability names (per-step permission, permission resolver). */
    public const PERMISSION_PATTERN = '/^[A-Za-z0-9_]+\.[A-Za-z0-9_]+\.[A-Za-z0-9_]+$/';

    private static ?Closure $superior = null;

    private static ?Closure $permissionHolders = null;

    private static ?Closure $actorNames = null;

    /** Used by the `requester_superior` resolver. Return a user id, a user model, a list of them, or null. */
    public static function resolveSuperiorUsing(?Closure $callback): void
    {
        self::$superior = $callback;
    }

    /** Replaces the `permission` resolver's default user scan with an app query. Return user ids or models. */
    public static function resolvePermissionHoldersUsing(?Closure $callback): void
    {
        self::$permissionHolders = $callback;
    }

    /** Display names for the timeline: receives a list of user ids, returns [id => name]. */
    public static function resolveActorNamesUsing(?Closure $callback): void
    {
        self::$actorNames = $callback;
    }

    public static function superiorResolver(): ?Closure
    {
        return self::$superior;
    }

    public static function permissionHoldersResolver(): ?Closure
    {
        return self::$permissionHolders;
    }

    public static function actorNamesResolver(): ?Closure
    {
        return self::$actorNames;
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function actorNames(array $userIds): array
    {
        if (self::$actorNames === null || $userIds === []) {
            return [];
        }
        $names = [];
        foreach ((array) (self::$actorNames)($userIds) as $id => $name) {
            $names[(string) $id] = (string) $name;
        }

        return $names;
    }

    /** Removes every registered hook (tests). */
    public static function flush(): void
    {
        self::$superior = self::$permissionHolders = self::$actorNames = null;
    }

    /**
     * Normalizes a resolver callback result to approver refs: null, an id, a model/Authenticatable,
     * an ['type' => ..., 'id' => ...] ref, or any iterable of those.
     *
     * @return list<array{type: string, id: string}>
     */
    public static function toApprovers(mixed $result): array
    {
        if ($result === null || $result === '') {
            return [];
        }
        if (is_array($result) && isset($result['type'], $result['id']) && is_scalar($result['id'])) {
            return [['type' => (string) $result['type'], 'id' => (string) $result['id']]];
        }
        if ($result instanceof Authenticatable) {
            return [['type' => 'user', 'id' => (string) $result->getAuthIdentifier()]];
        }
        if ($result instanceof Model) {
            return [['type' => 'user', 'id' => (string) $result->getKey()]];
        }
        if (is_scalar($result)) {
            return [['type' => 'user', 'id' => (string) $result]];
        }
        $refs = [];
        if (is_iterable($result)) {
            foreach ($result as $item) {
                array_push($refs, ...self::toApprovers($item));
            }
        }

        return array_values(array_unique($refs, SORT_REGULAR));
    }
}
