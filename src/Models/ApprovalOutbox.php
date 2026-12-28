<?php

namespace ESolution\ApprovalFlow\Models;

use Carbon\Carbon;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\ApprovalFlow\Events\ApprovalEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $event_type
 * @property array $payload
 * @property int $attempts
 * @property int $max_attempts
 * @property Carbon|null $next_retry_at
 * @property string|null $claimed_by
 * @property Carbon|null $claimed_at
 * @property Carbon|null $lease_expires_at
 * @property string $status
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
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

    /**
     * Records an approval event inside the caller's transaction. Default: a `pending` row for
     * approval:process-outbox. With `events.sync` the row is written already claimed (lease) and the
     * event is dispatched in-process right after commit, then marked delivered; if a listener throws,
     * the lease expires and the worker retries it (approval:process-outbox recovers expired leases).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function enqueue(string $eventType, array $payload, ?string $tenantId): void
    {
        $sync = (bool) config('approval-flow.events.sync', false);

        if (! config('approval-flow.outbox.enabled', true)) {
            if ($sync) {
                DB::afterCommit(fn () => static::dispatchNow($eventType, $payload, $tenantId, null));
            }

            return;
        }

        $row = [
            // 2.1 event rows take their id outside Str's uuid factory (forceCreate keeps it), so apps and this
            // package's legacy fixtures that pin Str::createUuidsUsing() sequences keep their 2.0 ids.
            'id' => isset(ApprovalEvent::ACTION_TYPES[$eventType]) ? Uuid::uuid4()->toString() : Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'event_type' => $eventType,
            'payload' => $payload,
            'max_attempts' => config('approval-flow.outbox.max_attempts', 3),
        ];
        if ($sync) {
            $row += [
                'status' => 'processing',
                'claimed_by' => 'sync',
                'claimed_at' => now(),
                'lease_expires_at' => now()->addSeconds((int) config('approval-flow.outbox.lease_seconds', 300)),
            ];
        }
        $entry = isset(ApprovalEvent::ACTION_TYPES[$eventType]) ? static::forceCreate($row) : static::create($row);

        if ($sync) {
            DB::afterCommit(fn () => static::dispatchNow($eventType, $payload, $tenantId, $entry));
        }
    }

    /** @param  array<string, mixed>  $payload */
    protected static function dispatchNow(string $eventType, array $payload, ?string $tenantId, ?self $entry): void
    {
        try {
            $event = ApprovalEvent::fromOutbox($eventType, $payload, $tenantId);
            app(TenantResolver::class)->runAs($tenantId, fn () => event($event));
            $entry && static::whereKey($entry->id)->where('claimed_by', 'sync')->update(['status' => 'delivered', 'updated_at' => now()]);
        } catch (\Throwable $e) {
            // The action is committed: report, never fail the request. The expired lease hands the row to the worker.
            report($e);
            $entry && static::whereKey($entry->id)->update(['last_error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeRetryable(Builder $query): Builder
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
