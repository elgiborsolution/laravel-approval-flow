<?php

namespace ESolution\ApprovalFlow\Models;

use ESolution\ApprovalFlow\Traits\HasGeneratedColumns;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property int $version
 * @property string $rejection_target
 * @property string|null $rejection_step_id
 * @property string $tenant_key
 * @property array<string, mixed>|null $options 2.1 workflow defaults for step options (see ApprovalWorkflowStep::option())
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalWorkflow extends Model
{
    use HasGeneratedColumns;
    use HasUuids;

    protected $guarded = ['id'];

    /** @var string[] */
    protected array $generatedColumns = ['tenant_key'];

    protected $casts = [
        'version' => 'integer',
        'options' => 'array',
    ];

    /** `options` is left out while unset, so 2.0 response bodies stay byte-identical. */
    public function toArray(): array
    {
        $array = parent::toArray();
        if (array_key_exists('options', $array) && $array['options'] === null) {
            unset($array['options']);
        }

        return $array;
    }

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'workflows';
    }

    /** @return HasMany<ApprovalWorkflowStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalWorkflowStep::class, 'workflow_id')->orderBy('order');
    }

    /** @return HasMany<ApprovalRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(ApprovalRule::class, 'workflow_id');
    }

    /** @return HasMany<ApprovalInstance, $this> */
    public function instances(): HasMany
    {
        return $this->hasMany(ApprovalInstance::class, 'workflow_id');
    }

    public function scopeActive(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('status', 'active');
    }
}
