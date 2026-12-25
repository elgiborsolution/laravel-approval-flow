<?php

namespace ESolution\ApprovalFlow\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Allow-list of approvable models: config('approval-flow.approvable_types')
 * (alias => class) plus the app's morph map. Nothing else is ever loaded.
 */
class ApprovableTypes
{
    /** @return class-string<Model>|null */
    public static function resolve(string $type): ?string
    {
        $types = (array) config('approval-flow.approvable_types', []);
        $class = $types[$type] ?? (in_array($type, $types, true) ? $type : Relation::getMorphedModel($type));

        return $class && is_subclass_of($class, Model::class) ? $class : null;
    }

    /**
     * Load a registered approvable that belongs to the tenant (when the model has a tenant_id).
     */
    public static function find(string $type, string $id, ?string $tenantId): ?Model
    {
        $class = static::resolve($type);
        $model = $class ? $class::find($id) : null;
        $owner = $model?->getAttributes()['tenant_id'] ?? null;

        return $model && ($owner === null || (string) $owner === (string) $tenantId) ? $model : null;
    }
}
