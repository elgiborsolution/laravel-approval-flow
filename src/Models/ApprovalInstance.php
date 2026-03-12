<?php

namespace ESolution\ApprovalFlow\Models;

use ESolution\ApprovalFlow\Traits\HasGeneratedColumns;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $approvable_type
 * @property string $approvable_id
 * @property string $workflow_id
 * @property string|null $rule_id
 * @property string|null $current_step_id
 * @property string $state
 * @property int $version
 * @property bool $is_skeleton
 * @property string|null $submitted_by_type
 * @property string|null $submitted_by_id
 * @property array|null $metadata
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalInstance extends Model
{
    use HasGeneratedColumns;
    use HasUuids;

    protected $guarded = ['id'];

    /** @var string[] */
    protected array $generatedColumns = ['pending_guard'];

    protected $casts = [
        'version' => 'integer',
        'is_skeleton' => 'boolean',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'instances';
    }

    /** @return BelongsTo<ApprovalWorkflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflow::class, 'workflow_id');
    }

    /** @return BelongsTo<ApprovalWorkflowStep, $this> */
    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflowStep::class, 'current_step_id');
    }

    /** @return HasMany<ApprovalTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(ApprovalTask::class, 'instance_id');
    }

    /** @return HasMany<ApprovalLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(ApprovalLog::class, 'instance_id');
    }

    public function isPending(): bool
    {
        return $this->state === 'pending';
    }

    public function scopePending(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('state', 'pending');
    }
}
