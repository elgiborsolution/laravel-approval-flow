<?php

namespace ESolution\ApprovalFlow\Commands;

use ESolution\ApprovalFlow\Services\SlaService;
use Illuminate\Console\Command;

class CheckSlaCommand extends Command
{
    protected $signature = 'approval:check-sla';

    protected $description = 'Check and enforce SLA rules on overdue approval tasks';

    public function handle(SlaService $slaService): int
    {
        $breaches = $slaService->checkBreaches();

        $this->info('Found '.count($breaches).' SLA breaches.');

        foreach ($breaches as $breach) {
            $this->line("  Task {$breach['task_id']} — action: {$breach['action']}, overdue: {$breach['overdue_hours']}h");
        }

        return self::SUCCESS;
    }
}
