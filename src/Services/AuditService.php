<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Contracts\AuditAnchor;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Models\ApprovalAuditCheckpoint;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditService
{
    public function __construct(
        protected ?IdentityResolver $identityResolver = null,
        protected ?AuditAnchor $auditAnchor = null,
    ) {}

    /**
     * Append a tamper-evident audit log entry with hash chaining.
     */
    public function log(
        ApprovalInstance $instance,
        string $action,
        string $statusFrom,
        string $statusTo,
        ?string $taskId = null,
        ?string $comment = null,
        array $metadata = [],
    ): ApprovalLog {
        return DB::transaction(function () use ($instance, $action, $statusFrom, $statusTo, $taskId, $comment, $metadata) {
            $algo = config('approval-flow.audit_hash_algo', 'sha256');

            // Lock the instance row so concurrent writers read the chain tail one at a time (no fork)
            ApprovalInstance::whereKey($instance->id)->lockForUpdate()->first(['id']);

            $last = $this->lastEntry($instance->id);
            $prevHash = $last?->entry_hash ?? str_repeat('0', 64);
            $now = now()->startOfSecond(); // same value hashed and stored as created_at

            $entryHash = $this->computeHash($algo, [
                'prev_hash' => $prevHash,
                'instance_id' => $instance->id,
                'action' => $action,
                'actor_type' => $this->identityResolver?->getActorType() ?? 'system',
                'actor_id' => $this->identityResolver?->getActorId() ?? 'system',
                'status_from' => $statusFrom,
                'status_to' => $statusTo,
                'timestamp' => $now->toIso8601String(),
            ]);

            return ApprovalLog::create([
                'id' => Str::uuid()->toString(),
                'tenant_id' => $instance->tenant_id,
                'instance_id' => $instance->id,
                'seq' => ($last?->seq ?? 0) + 1,
                'task_id' => $taskId,
                'rule_id' => $instance->rule_id,
                'approvable_type' => $instance->approvable_type,
                'approvable_id' => $instance->approvable_id,
                'action' => $action,
                'actor_type' => $this->identityResolver?->getActorType() ?? 'system',
                'actor_id' => $this->identityResolver?->getActorId() ?? 'system',
                'comment' => $comment,
                'status_from' => $statusFrom,
                'status_to' => $statusTo,
                'prev_hash' => $prevHash,
                'entry_hash' => $entryHash,
                'request_id' => request()->header('X-Request-ID'),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'metadata' => ! empty($metadata) ? $metadata : null,
                'created_at' => $now,
            ]);
        });
    }

    /**
     * Verify the hash chain integrity for an instance.
     */
    public function verifyChain(string $instanceId): array
    {
        $logs = $this->chainOrdered(ApprovalLog::where('instance_id', $instanceId))->get();

        if ($logs->isEmpty()) {
            return ['valid' => true, 'count' => 0, 'errors' => []];
        }

        $errors = [];
        $algo = config('approval-flow.audit_hash_algo', 'sha256');
        $expectedPrevHash = str_repeat('0', 64);

        foreach ($logs as $index => $logEntry) {
            // Check prev_hash linkage
            if ($logEntry->prev_hash !== $expectedPrevHash) {
                $errors[] = [
                    'index' => $index,
                    'log_id' => $logEntry->id,
                    'error' => 'prev_hash mismatch',
                    'expected' => $expectedPrevHash,
                    'actual' => $logEntry->prev_hash,
                ];
            }

            // Recompute entry hash
            $recomputed = $this->computeHash($algo, [
                'prev_hash' => $logEntry->prev_hash,
                'instance_id' => $logEntry->instance_id,
                'action' => $logEntry->action,
                'actor_type' => $logEntry->actor_type,
                'actor_id' => $logEntry->actor_id,
                'status_from' => $logEntry->status_from,
                'status_to' => $logEntry->status_to,
                'timestamp' => $logEntry->created_at->toIso8601String(),
            ]);

            if ($logEntry->entry_hash !== $recomputed) {
                $errors[] = [
                    'index' => $index,
                    'log_id' => $logEntry->id,
                    'error' => 'entry_hash tampered',
                    'expected' => $recomputed,
                    'actual' => $logEntry->entry_hash,
                ];
            }

            $expectedPrevHash = $logEntry->entry_hash;
        }

        return [
            'valid' => empty($errors),
            'count' => $logs->count(),
            'errors' => $errors,
        ];
    }

    /**
     * Create and seal an audit checkpoint for a batch of log entries.
     */
    public function createCheckpoint(?string $tenantId = null): ?ApprovalAuditCheckpoint
    {
        $lastCheckpoint = ApprovalAuditCheckpoint::where(function ($q) use ($tenantId) {
            $tenantId ? $q->where('tenant_id', $tenantId) : $q->whereNull('tenant_id');
        })
            ->orderByDesc('created_at')
            ->first();

        $windowStart = $lastCheckpoint ? $lastCheckpoint->window_end : now()->subDay();
        $windowEnd = now();

        // Get unanchored logs in this window
        $logs = ApprovalLog::whereNull('batch_id')
            ->where(function ($q) use ($tenantId) {
                $tenantId ? $q->where('tenant_id', $tenantId) : $q->whereNull('tenant_id');
            })
            ->whereBetween('created_at', [$windowStart, $windowEnd])
            ->orderBy('created_at')
            ->get();

        if ($logs->isEmpty()) {
            return null;
        }

        $batchId = Str::uuid()->toString();
        $algo = config('approval-flow.audit_hash_algo', 'sha256');
        $batchHash = hash($algo, $logs->pluck('entry_hash')->join(''));

        return DB::transaction(function () use (
            $batchId, $tenantId, $batchHash, $windowStart, $windowEnd,
            $logs, $lastCheckpoint
        ) {
            $checkpoint = ApprovalAuditCheckpoint::create([
                'id' => $batchId,
                'tenant_id' => $tenantId,
                'batch_hash' => $batchHash,
                'window_start' => $windowStart,
                'window_end' => $windowEnd,
                'log_count' => $logs->count(),
                'first_entry_hash' => $logs->first()->entry_hash,
                'last_entry_hash' => $logs->last()->entry_hash,
                'prev_checkpoint_id' => $lastCheckpoint?->id,
                'prev_batch_hash' => $lastCheckpoint?->batch_hash,
                'state' => 'sealed',
                'sealed_at' => now(),
            ]);

            // Link logs to this checkpoint (anchoring bypass)
            $this->anchorLogs($batchId, $logs->pluck('id')->toArray());

            return $checkpoint;
        });
    }

    /**
     * Anchor a sealed checkpoint to an external tamper-proof store.
     */
    public function anchorCheckpoint(string $checkpointId): ApprovalAuditCheckpoint
    {
        $checkpoint = ApprovalAuditCheckpoint::findOrFail($checkpointId);

        if ($checkpoint->state !== 'sealed') {
            throw new \RuntimeException("Checkpoint {$checkpointId} must be sealed before anchoring (current: {$checkpoint->state})");
        }

        if (! $this->auditAnchor) {
            throw new \RuntimeException('No audit anchor configured');
        }

        $anchorRef = $this->auditAnchor->anchor(
            $checkpoint->id,
            $checkpoint->batch_hash,
            $checkpoint->window_start,
            $checkpoint->window_end,
        );

        $checkpoint->anchor_ref = $anchorRef;
        $checkpoint->state = 'anchored';
        $checkpoint->anchored_at = now();
        $checkpoint->save();

        // Update logs with anchor reference
        $this->updateLogAnchorRef($checkpoint->id, $anchorRef);

        return $checkpoint;
    }

    // ──────────────────────────────────────────────────────
    // Internal helpers
    // ──────────────────────────────────────────────────────

    protected function lastEntry(string $instanceId): ?ApprovalLog
    {
        return $this->chainOrdered(ApprovalLog::where('instance_id', $instanceId), 'desc')->first();
    }

    /**
     * Chain order: legacy rows without seq (pre-1.1.0, by created_at) first, then by seq.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<ApprovalLog>  $query
     * @return \Illuminate\Database\Eloquent\Builder<ApprovalLog>
     */
    protected function chainOrdered($query, string $direction = 'asc')
    {
        return $query
            ->orderByRaw('CASE WHEN seq IS NULL THEN 0 ELSE 1 END '.$direction) // portable NULLS FIRST
            ->orderBy('seq', $direction)
            ->orderBy('created_at', $direction);
    }

    protected function computeHash(string $algo, array $data): string
    {
        return hash($algo, json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * Link logs to a checkpoint batch (requires anchoring bypass).
     */
    protected function anchorLogs(string $batchId, array $logIds): void
    {
        try {
            app()->instance('approval.anchoring_active', true);

            // Set DB session variable for trigger/RLS bypass
            $driver = DB::connection()->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared('SET @approval_anchoring_active = 1');
            } elseif ($driver === 'pgsql') {
                DB::unprepared("SET LOCAL approval.anchoring_active = 'true'");
            }

            ApprovalLog::whereIn('id', $logIds)->update(['batch_id' => $batchId]);
        } finally {
            app()->instance('approval.anchoring_active', false);

            $driver = DB::connection()->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared('SET @approval_anchoring_active = 0');
            }
            // PG SET LOCAL auto-resets at end of transaction
        }
    }

    /**
     * Update anchor_ref on logs for a checkpoint (requires anchoring bypass).
     */
    protected function updateLogAnchorRef(string $batchId, string $anchorRef): void
    {
        try {
            app()->instance('approval.anchoring_active', true);

            $driver = DB::connection()->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared('SET @approval_anchoring_active = 1');
            } elseif ($driver === 'pgsql') {
                DB::unprepared("SET LOCAL approval.anchoring_active = 'true'");
            }

            ApprovalLog::where('batch_id', $batchId)->update(['anchor_ref' => $anchorRef]);
        } finally {
            app()->instance('approval.anchoring_active', false);

            $driver = DB::connection()->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared('SET @approval_anchoring_active = 0');
            }
            // PG SET LOCAL auto-resets at end of transaction
        }
    }
}
