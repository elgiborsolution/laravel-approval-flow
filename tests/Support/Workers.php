<?php

namespace ESolution\ApprovalFlow\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Starts one PHP process per argument list (each its own DB connection), releases them together, waits. */
final class Workers
{
    /**
     * @param  list<list<string>>  $args  argv per worker
     * @return list<array<string, mixed>> each worker's JSON output
     */
    public static function run(string $script, array $args): array
    {
        $dir = sys_get_temp_dir().'/approval-workers-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $workers = [];
        try {
            foreach ($args as $i => $argv) {
                $worker = new Process([PHP_BINARY, __DIR__.'/'.$script, ...$argv], env: ['WORKER_READY' => "$dir/ready-$i", 'WORKER_GO' => "$dir/go"]);
                $worker->setTimeout(120);
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 60;
            foreach ($workers as $i => $worker) {
                while (! is_file("$dir/ready-$i")) {
                    if (! $worker->isRunning() || microtime(true) > $deadline) {
                        throw new RuntimeException('Worker did not become ready: '.$worker->getErrorOutput().$worker->getOutput());
                    }
                    usleep(10000);
                    clearstatcache();
                }
            }
            touch("$dir/go");
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                if (! $worker->isSuccessful()) {
                    throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
                }
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }
}
