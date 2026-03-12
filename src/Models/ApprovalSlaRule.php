<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $step_id
 * @property int $duration_hours
 * @property string $action_key
 * @property array|null $action_params
 * @property int $priority
 * @property bool $is_active
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalSlaRule extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'action_params' => 'array',
        'duration_hours' => 'integer',
        'priority' => 'integer',
        'is_active' => 'boolean',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'sla_rules';
    }

    /** @return BelongsTo<ApprovalWorkflowStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflowStep::class, 'step_id');
    }
}
