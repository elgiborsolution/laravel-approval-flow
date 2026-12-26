<?php

namespace ESolution\ApprovalFlow\Commands;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'approval:install {--force : Overwrite already published files}';

    protected $description = 'Publish the approval-flow config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['approval-flow-config']);
        $this->permissionsHint('approval-flow');
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'Schedule approval:process-outbox, approval:check-sla, approval:anchor-audit, approval:metrics-snapshot and approval:purge-retained',
            'Register your approvable models in config/approval-flow.php `approvable_types`',
        ]);

        return self::SUCCESS;
    }
}
