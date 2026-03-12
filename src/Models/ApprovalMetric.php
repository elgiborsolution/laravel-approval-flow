<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string|null $module
 * @property int $pending_count
 * @property int $approved_count
 * @property int $rejected_count
 * @property int $sla_breach_count
 * @property float|null $avg_approval_latency_hours
 * @property string $period_type
 * @property \Carbon\Carbon $period_start
 * @property \Carbon\Carbon $period_end
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalMetric extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'pending_count' => 'integer',
        'approved_count' => 'integer',
        'rejected_count' => 'integer',
        'sla_breach_count' => 'integer',
        'avg_approval_latency_hours' => 'float',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'metrics';
    }
}
