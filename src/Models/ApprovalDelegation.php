<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $delegator_type
 * @property string $delegator_id
 * @property string $delegate_type
 * @property string $delegate_id
 * @property string|null $module
 * @property \Carbon\Carbon $valid_from
 * @property \Carbon\Carbon|null $valid_until
 * @property bool $is_active
 * @property string|null $reason
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalDelegation extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'valid_from' => 'date',
        'valid_until' => 'date',
        'is_active' => 'boolean',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'delegations';
    }

    public function scopeActive(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_active', true)
            ->where('valid_from', '<=', now())
            ->where(function ($q) {
                $q->whereNull('valid_until')->orWhere('valid_until', '>=', now());
            });
    }
}
