<?php

namespace ESolution\ApprovalFlow\Models;

use ESolution\ApprovalFlow\Traits\HasGeneratedColumns;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $instance_id
 * @property string $step_id
 * @property string $assignee_type
 * @property string $assignee_id
 * @property string|null $original_assignee_type
 * @property string|null $original_assignee_id
 * @property string $state
 * @property int $version
 * @property string|null $idempotency_key
 * @property \Carbon\Carbon|null $idempotency_expires_at
 * @property \Carbon\Carbon|null $due_at
 * @property \Carbon\Carbon|null $acted_at
 * @property string|null $comment
 * @property array|null $metadata
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalTask extends Model
{
    use HasGeneratedColumns;
    use HasUuids;

    protected $guarded = ['id'];

    /** @var string[] */
    protected array $generatedColumns = ['tenant_key_idem'];

    protected $casts = [
        'version' => 'integer',
        'metadata' => 'array',
        'due_at' => 'datetime',
        'acted_at' => 'datetime',
        'idempotency_expires_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'tasks';
    }

    /** @return BelongsTo<ApprovalInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ApprovalInstance::class, 'instance_id');
    }

    /** @return BelongsTo<ApprovalWorkflowStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflowStep::class, 'step_id');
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
