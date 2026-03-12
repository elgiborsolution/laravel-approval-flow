<?php

namespace ESolution\ApprovalFlow\Commands;

use ESolution\ApprovalFlow\Services\AuditService;
use Illuminate\Console\Command;

class AnchorAuditCommand extends Command
{
    protected $signature = 'approval:anchor-audit
        {--tenant= : Optional tenant ID}';

    protected $description = 'Create and anchor audit checkpoints for approval logs';

    public function handle(AuditService $auditService): int
    {
        $tenantId = $this->option('tenant');

        $this->info('Creating checkpoint...');
        $checkpoint = $auditService->createCheckpoint($tenantId);

        if (! $checkpoint) {
            $this->info('No new logs to checkpoint.');

            return self::SUCCESS;
        }

        $this->info("Checkpoint created: {$checkpoint->id} ({$checkpoint->log_count} logs)");

        $this->info('Anchoring checkpoint...');
        $anchored = $auditService->anchorCheckpoint($checkpoint->id);
        $this->info("Anchored: {$anchored->anchor_ref}");

        return self::SUCCESS;
    }
}
