<?php

namespace ESolution\ApprovalFlow\Models;

use ESolution\ApprovalFlow\Traits\HasGeneratedColumns;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $module
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property string $condition_type
 * @property array $conditions
 * @property string|null $workflow_id
 * @property string $status
 * @property int $version
 * @property int $priority
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalRule extends Model
{
    use HasGeneratedColumns;
    use HasUuids;

    protected $guarded = ['id'];

    /** @var string[] */
    protected array $generatedColumns = ['tenant_key', 'module_key'];

    protected $casts = [
        'conditions' => 'array',
        'version' => 'integer',
        'priority' => 'integer',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'rules';
    }

    /** @return BelongsTo<ApprovalWorkflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflow::class, 'workflow_id');
    }

    public function scopeActive(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('status', 'active');
    }
}
