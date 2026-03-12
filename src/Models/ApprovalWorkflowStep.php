<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $workflow_id
 * @property int $order
 * @property string $name
 * @property string|null $description
 * @property string $resolver_key
 * @property array|null $resolver_params
 * @property string $approval_type
 * @property bool $can_delegate
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalWorkflowStep extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'resolver_params' => 'array',
        'order' => 'integer',
        'can_delegate' => 'boolean',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'workflow_steps';
    }

    /** @return BelongsTo<ApprovalWorkflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflow::class, 'workflow_id');
    }

    /** @return HasMany<ApprovalSlaRule, $this> */
    public function slaRules(): HasMany
    {
        return $this->hasMany(ApprovalSlaRule::class, 'step_id');
    }
}
