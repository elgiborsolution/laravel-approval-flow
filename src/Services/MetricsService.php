<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalMetric;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MetricsService
{
    /**
     * Take a snapshot of current approval metrics.
     */
    public function snapshot(?string $tenantId = null, ?string $module = null): ApprovalMetric
    {
        $periodType = config('approval-flow.metrics.snapshot_interval', 'hourly');

        $periodStart = match ($periodType) {
            'daily' => now()->startOfDay(),
            default => now()->startOfHour(),
        };

        $periodEnd = match ($periodType) {
            'daily' => now()->endOfDay(),
            default => now()->endOfHour(),
        };

        $baseQuery = ApprovalInstance::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($module, fn ($q) => $q->where('approvable_type', 'LIKE', "%{$module}%"));

        $pendingCount = (clone $baseQuery)->where('state', 'pending')->count();
        $approvedCount = (clone $baseQuery)->where('state', 'approved')
            ->whereBetween('updated_at', [$periodStart, $periodEnd])->count();
        $rejectedCount = (clone $baseQuery)->where('state', 'rejected')
            ->whereBetween('updated_at', [$periodStart, $periodEnd])->count();

        // SLA breaches: tasks past due_at that are still pending
        $slaBreachCount = ApprovalTask::pending()
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->count();

        // Average latency (hours) for tasks completed in this period
        $avgLatency = ApprovalTask::whereNotNull('acted_at')
            ->whereBetween('acted_at', [$periodStart, $periodEnd])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->select(DB::raw('AVG(TIMESTAMPDIFF(HOUR, created_at, acted_at)) as avg_hours'))
            ->value('avg_hours');

        return ApprovalMetric::create([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'module' => $module,
            'pending_count' => $pendingCount,
            'approved_count' => $approvedCount,
            'rejected_count' => $rejectedCount,
            'sla_breach_count' => $slaBreachCount,
            'avg_approval_latency_hours' => $avgLatency ? (float) $avgLatency : null,
            'period_type' => $periodType,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ]);
    }

    /**
     * Get latest metrics for a given context.
     */
    public function getLatest(?string $tenantId = null, ?string $module = null): ?ApprovalMetric
    {
        return ApprovalMetric::when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($module, fn ($q) => $q->where('module', $module))
            ->orderByDesc('period_start')
            ->first();
    }

    /**
     * Get metrics history.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ApprovalMetric>
     */
    public function getHistory(
        ?string $tenantId = null,
        ?string $module = null,
        int $limit = 24,
    ): \Illuminate\Database\Eloquent\Collection {
        return ApprovalMetric::when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($module, fn ($q) => $q->where('module', $module))
            ->orderByDesc('period_start')
            ->limit($limit)
            ->get();
    }
}
