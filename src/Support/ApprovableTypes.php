<?php

namespace ESolution\ApprovalFlow\Support;

use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Allow-list of approvable models: config('approval-flow.approvable_types')
 * plus the app's morph map. Nothing else is ever loaded.
 *
 * Entry forms (key = alias or morph class):
 *   'alias' => Model::class                                            // tenant column 'tenant_id'
 *   'alias' => ['model' => Model::class, 'tenant_column' => 'organization_id']
 *   'alias' => ['model' => Model::class, 'tenant_scoped' => false]    // explicit opt-out
 */
class ApprovableTypes
{
    /**
     * @return array{model: class-string<Model>, tenant_column: ?string}|null
     */
    public static function definition(string $type): ?array
    {
        $types = (array) config('approval-flow.approvable_types', []);
        $entry = $types[$type] ?? null;

        if ($entry === null) {
            // Value-only entries (list form) or the morph map
            foreach ($types as $candidate) {
                if ($candidate === $type || (is_array($candidate) && ($candidate['model'] ?? null) === $type)) {
                    $entry = $candidate;
                    break;
                }
            }
            $entry ??= Relation::getMorphedModel($type);
        }

        $model = is_array($entry) ? ($entry['model'] ?? null) : $entry;
        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            return null;
        }

        $scoped = ! is_array($entry) || ($entry['tenant_scoped'] ?? true) !== false;

        return [
            'model' => $model,
            'tenant_column' => $scoped ? (is_array($entry) ? ($entry['tenant_column'] ?? 'tenant_id') : 'tenant_id') : null,
        ];
    }

    /** @return class-string<Model>|null */
    public static function resolve(string $type): ?string
    {
        return static::definition($type)['model'] ?? null;
    }

    /**
     * Load a registered approvable owned by the tenant. Fails closed (422) when
     * a tenant-scoped type's model has no tenant column.
     */
    public static function find(string $type, string $id, ?string $tenantId): ?Model
    {
        $def = static::definition($type);
        $model = $def ? $def['model']::find($id) : null;

        if (! $model || $def['tenant_column'] === null) {
            return $model;
        }

        $attributes = $model->getAttributes();
        if (! array_key_exists($def['tenant_column'], $attributes)) {
            throw new UnauthorizedActionException(
                "Approvable type '{$type}' has no '{$def['tenant_column']}' column; set tenant_column or 'tenant_scoped' => false",
                422
            );
        }

        $owner = $attributes[$def['tenant_column']];

        return ($owner === null ? null : (string) $owner) === $tenantId ? $model : null;
    }
}
