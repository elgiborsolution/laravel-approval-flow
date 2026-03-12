<?php

namespace ESolution\ApprovalFlow\Commands;

use ESolution\ApprovalFlow\Services\RetentionService;
use Illuminate\Console\Command;

class PurgeRetainedCommand extends Command
{
    protected $signature = 'approval:purge-retained
        {--tenant= : Optional tenant ID to target}';

    protected $description = 'Purge approval data older than configured retention thresholds';

    public function handle(RetentionService $retentionService): int
    {
        $tenantId = $this->option('tenant');

        $stats = $retentionService->purge($tenantId);

        if (isset($stats['skipped'])) {
            $this->warn("Skipped: {$stats['reason']}");

            return self::SUCCESS;
        }

        $this->info('Retention purge complete:');
        $this->line("  Logs deleted: {$stats['logs_deleted']}");
        $this->line("  Instances skeletonized: {$stats['instances_skeletonized']}");
        $this->line("  Checkpoints purged: {$stats['checkpoints_purged']}");

        return self::SUCCESS;
    }
}
