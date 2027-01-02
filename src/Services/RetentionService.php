<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Models\ApprovalAuditCheckpoint;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalLog;
use ESolution\ApprovalFlow\Models\ApprovalRetentionPolicy;
use Illuminate\Support\Facades\DB;

class RetentionService
{
    /**
     * Purge data older than retention policy thresholds.
     * Only purges logs for checkpoints that are anchored.
     */
    public function purge(?string $tenantId = null): array
    {
        $policy = $this->resolvePolicy($tenantId);

        if ($policy?->legal_hold) {
            return ['skipped' => true, 'reason' => 'Legal hold active'];
        }

        $logsDays = $policy?->retain_logs_days ?? (int) config('approval-flow.retention.logs_days', 365);
        $instancesDays = $policy?->retain_instances_days ?? (int) config('approval-flow.retention.instances_days', 365);

        $logsCutoff = now()->subDays($logsDays);
        $instancesCutoff = now()->subDays($instancesDays);

        return DB::transaction(function () use ($logsCutoff, $instancesCutoff, $tenantId) {
            $stats = ['logs_deleted' => 0, 'instances_skeletonized' => 0, 'checkpoints_purged' => 0];

            // 1. Delete logs only for anchored checkpoints older than cutoff
            $anchoredCheckpoints = ApprovalAuditCheckpoint::where('state', 'anchored')
                ->where('window_end', '<', $logsCutoff)
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->pluck('id');

            if ($anchoredCheckpoints->isNotEmpty()) {
                $driver = DB::connection()->getDriverName();

                try {
                    app()->instance('approval.retention_active', true);

                    $driver = DB::connection()->getDriverName();
                    if (in_array($driver, ['mysql', 'mariadb'], true)) {
                        DB::unprepared('SET @approval_retention_active = 1');
                    }
                    if ($driver === 'pgsql') {
                        DB::unprepared("SET LOCAL approval.retention_active = 'true'");
                    }

                    $stats['logs_deleted'] = ApprovalLog::whereIn('batch_id', $anchoredCheckpoints)
                        ->delete();
                } finally {
                    app()->instance('approval.retention_active', false);

                    if (in_array($driver, ['mysql', 'mariadb'], true)) {
                        DB::unprepared('SET @approval_retention_active = 0');
                    }
                }

                // Mark checkpoints as purged
                $stats['checkpoints_purged'] = ApprovalAuditCheckpoint::whereIn('id', $anchoredCheckpoints)
                    ->update(['state' => 'purged', 'purged_at' => now()]);
            }

            // 2. Skeletonize old instances (keep row for FK, strip PII)
            $stats['instances_skeletonized'] = ApprovalInstance::whereIn('state', ['approved', 'rejected', 'cancelled', 'expired'])
                ->where('updated_at', '<', $instancesCutoff)
                ->where('is_skeleton', false)
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->update([
                    'is_skeleton' => true,
                    'metadata' => null,
                    'submitted_by_type' => null,
                    'submitted_by_id' => null,
                ]);

            return $stats;
        });
    }

    protected function resolvePolicy(?string $tenantId): ?ApprovalRetentionPolicy
    {
        return ApprovalRetentionPolicy::where(function ($q) use ($tenantId) {
            $tenantId ? $q->where('tenant_id', $tenantId) : $q->whereNull('tenant_id');
        })
            ->first();
    }
}
