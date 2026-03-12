<?php

namespace ESolution\ApprovalFlow\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $event_type
 * @property array $payload
 * @property int $attempts
 * @property int $max_attempts
 * @property \Carbon\Carbon|null $next_retry_at
 * @property string|null $claimed_by
 * @property \Carbon\Carbon|null $claimed_at
 * @property \Carbon\Carbon|null $lease_expires_at
 * @property string $status
 * @property string|null $last_error
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalOutbox extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'next_retry_at' => 'datetime',
        'claimed_at' => 'datetime',
        'lease_expires_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'outbox';
    }

    public function scopePending(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeRetryable(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<', now());
            });
    }
}
