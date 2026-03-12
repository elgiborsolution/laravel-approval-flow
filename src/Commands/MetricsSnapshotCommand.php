<?php

namespace ESolution\ApprovalFlow\Commands;

use ESolution\ApprovalFlow\Services\MetricsService;
use Illuminate\Console\Command;

class MetricsSnapshotCommand extends Command
{
    protected $signature = 'approval:metrics-snapshot
        {--tenant= : Optional tenant ID}
        {--module= : Optional module filter}';

    protected $description = 'Take a snapshot of current approval metrics';

    public function handle(MetricsService $metricsService): int
    {
        $metric = $metricsService->snapshot(
            tenantId: $this->option('tenant'),
            module: $this->option('module'),
        );

        $this->info('Metrics snapshot created:');
        $this->line("  Pending: {$metric->pending_count}");
        $this->line("  Approved: {$metric->approved_count}");
        $this->line("  Rejected: {$metric->rejected_count}");
        $this->line("  SLA breaches: {$metric->sla_breach_count}");
        $this->line('  Avg latency: '.($metric->avg_approval_latency_hours ?? 'N/A').'h');

        return self::SUCCESS;
    }
}
