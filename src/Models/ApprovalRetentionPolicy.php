<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string|null $module
 * @property int $retain_logs_days
 * @property int $retain_instances_days
 * @property bool $legal_hold
 * @property string|null $legal_hold_reason
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalRetentionPolicy extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'retain_logs_days' => 'integer',
        'retain_instances_days' => 'integer',
        'legal_hold' => 'boolean',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'retention_policies';
    }
}
