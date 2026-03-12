<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $batch_hash
 * @property string|null $anchor_ref
 * @property \Carbon\Carbon $window_start
 * @property \Carbon\Carbon $window_end
 * @property int $log_count
 * @property string $first_entry_hash
 * @property string $last_entry_hash
 * @property string|null $prev_checkpoint_id
 * @property string|null $prev_batch_hash
 * @property string $state
 * @property \Carbon\Carbon|null $sealed_at
 * @property \Carbon\Carbon|null $anchored_at
 * @property \Carbon\Carbon|null $purged_at
 * @property \Carbon\Carbon|null $created_at
 */
class ApprovalAuditCheckpoint extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'log_count' => 'integer',
        'window_start' => 'datetime',
        'window_end' => 'datetime',
        'sealed_at' => 'datetime',
        'anchored_at' => 'datetime',
        'purged_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'audit_checkpoints';
    }

    /** @return HasMany<ApprovalLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(ApprovalLog::class, 'batch_id');
    }

    /** @return BelongsTo<self, $this> */
    public function previousCheckpoint(): BelongsTo
    {
        return $this->belongsTo(self::class, 'prev_checkpoint_id');
    }

    public function isOpen(): bool
    {
        return $this->state === 'open';
    }

    public function isSealed(): bool
    {
        return $this->state === 'sealed';
    }

    public function isAnchored(): bool
    {
        return $this->state === 'anchored';
    }
}
