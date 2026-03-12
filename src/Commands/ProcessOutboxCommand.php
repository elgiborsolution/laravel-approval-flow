<?php

namespace ESolution\ApprovalFlow\Commands;

use ESolution\ApprovalFlow\Services\OutboxProcessor;
use Illuminate\Console\Command;

class ProcessOutboxCommand extends Command
{
    protected $signature = 'approval:process-outbox
        {--batch=50 : Number of entries to process per run}
        {--recover : Also recover expired leases}';

    protected $description = 'Process pending outbox entries for approval notifications';

    public function handle(OutboxProcessor $processor): int
    {
        if ($this->option('recover')) {
            $recovered = $processor->recoverExpiredLeases();
            $this->info("Recovered {$recovered} expired leases.");
        }

        $batch = (int) $this->option('batch');
        $results = $processor->process($batch);

        $delivered = collect($results)->where('status', 'delivered')->count();
        $failed = collect($results)->where('status', 'failed')->count();

        $this->info("Processed {$delivered} delivered, {$failed} failed out of ".count($results).' entries.');

        return self::SUCCESS;
    }
}
