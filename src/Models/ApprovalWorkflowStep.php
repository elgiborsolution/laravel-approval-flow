<?php

namespace ESolution\ApprovalFlow\Models;

use Carbon\Carbon;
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
 * @property array<string, mixed>|null $options 2.1 step options: key, label, permission, checklist, allow_return,
 *                                              reason_required_on_reject, reason_required_on_return, resubmit_to, max_resubmits
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ApprovalWorkflowStep extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'resolver_params' => 'array',
        'order' => 'integer',
        'can_delegate' => 'boolean',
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

    /** Step option, else the workflow's option of the same name, else $default. */
    public function option(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $this->workflow?->options[$name] ?? $default;
    }

    /** Stable key for UIs and events: options.key, else the step order. */
    public function key(): string
    {
        return (string) ($this->options['key'] ?? $this->order);
    }

    /** 3-segment ability required to act on this step (in addition to being an assigned approver), or null. */
    public function permission(): ?string
    {
        $permission = $this->options['permission'] ?? null;

        return is_string($permission) && $permission !== '' ? $permission : null;
    }

    /**
     * Review checklist, normalized: a plain string item is a required item with the key as label.
     *
     * @return list<array{key: string, label: string, required: bool}>
     */
    public function checklist(): array
    {
        $items = [];
        foreach ((array) ($this->options['checklist'] ?? []) as $item) {
            $item = is_string($item) ? ['key' => $item] : (array) $item;
            if (! isset($item['key']) || ! is_scalar($item['key'])) {
                continue;
            }
            $key = (string) $item['key'];
            $items[] = ['key' => $key, 'label' => (string) ($item['label'] ?? $key), 'required' => (bool) ($item['required'] ?? true)];
        }

        return $items;
    }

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
