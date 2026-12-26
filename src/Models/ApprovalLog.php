<?php

namespace ESolution\ApprovalFlow\Models;

use ESolution\ApprovalFlow\Traits\AppendOnlyGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $instance_id
 * @property string|null $task_id
 * @property string|null $rule_id
 * @property string $approvable_type
 * @property string $approvable_id
 * @property string $action
 * @property string $actor_type
 * @property string $actor_id
 * @property string|null $delegate_from_type
 * @property string|null $delegate_from_id
 * @property string|null $comment
 * @property string $status_from
 * @property string $status_to
 * @property string $prev_hash
 * @property string $entry_hash
 * @property int|null $seq
 * @property string|null $batch_id
 * @property string|null $anchor_ref
 * @property string|null $request_id
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property array|null $metadata
 * @property \Carbon\Carbon $created_at
 */
class ApprovalLog extends Model
{
    use AppendOnlyGuard;
    use HasUuids;

    public const UPDATED_AT = null; // Immutable — no updated_at column

    protected $guarded = ['id'];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'logs';
    }

    /** @return BelongsTo<ApprovalInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ApprovalInstance::class, 'instance_id');
    }

    /** @return BelongsTo<ApprovalTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ApprovalTask::class, 'task_id');
    }

    /** @return BelongsTo<ApprovalAuditCheckpoint, $this> */
    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(ApprovalAuditCheckpoint::class, 'batch_id');
    }
}
