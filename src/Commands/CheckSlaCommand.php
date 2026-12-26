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

        $failed = 0;

        foreach ($breaches as $breach) {
            if (isset($breach['error'])) {
                $failed++;
                $this->error("  Task {$breach['task_id']} — action: {$breach['action']} FAILED: {$breach['error']}");

                continue;
            }

            $this->line("  Task {$breach['task_id']} — action: {$breach['action']}, overdue: {$breach['overdue_hours']}h");
        }

        if ($failed > 0) {
            $this->error("{$failed} SLA action(s) failed; see log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
