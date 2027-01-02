<?php

// One approver process with its own DB connection (started by Workers::run('approve-worker.php', [[taskId], ...])).
// Boots the package test app against TEST_DB_DRIVER, waits for the barrier, approves its task once.
require dirname(__DIR__, 2).'/vendor/autoload.php';

use ESolution\ApprovalFlow\Services\WorkflowEngine;
use ESolution\ApprovalFlow\Tests\Support\ListResolver;
use ESolution\ApprovalFlow\Tests\TestCase;

if (! in_array(getenv('TEST_DB_DRIVER'), ['mysql', 'mariadb', 'pgsql'], true)) {
    throw new RuntimeException('Worker requires TEST_DB_DRIVER=mysql|mariadb|pgsql.');
}

final class ApproveWorker extends TestCase
{
    public function boot(): void
    {
        parent::setUp();
    }

    /** No migrations and no wrapping transaction: the parent test committed the fixture. */
    public function refreshDatabase(): void {}

    public function placeholder(): void {}
}

foreach (['APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE'] as $variable) {
    $path = 'bootstrap/cache/approval-worker-'.getmypid().'-'.$variable.'.php';
    putenv("$variable=$path");
    $_ENV[$variable] = $path;
    register_shutdown_function(fn () => @unlink(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/'.$path));
}
(new ApproveWorker('placeholder'))->boot();
config(['approval-flow.approver_resolvers' => ['list' => ListResolver::class]]);
$engine = app(WorkflowEngine::class);

touch(getenv('WORKER_READY'));
while (! is_file(getenv('WORKER_GO'))) {
    usleep(1000);
    clearstatcache();
}

try {
    $engine->approve($argv[1]);
    echo json_encode(['result' => 'approved']);
} catch (Throwable $e) {
    echo json_encode(['result' => 'refused', 'error' => $e::class.': '.$e->getMessage()]);
}
