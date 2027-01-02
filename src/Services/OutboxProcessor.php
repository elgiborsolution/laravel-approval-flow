<?php

namespace ESolution\ApprovalFlow\Services;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\ApprovalFlow\Events\ApprovalEvent;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OutboxProcessor
{
    /**
     * Process pending outbox entries using SKIP LOCKED + lease-based claiming.
     */
    public function process(int $batchSize = 50): array
    {
        $leaseSeconds = (int) config('approval-flow.outbox.lease_seconds', 300);
        $workerId = Str::uuid()->toString();
        $processed = [];

        // Claim entries using SKIP LOCKED (parallel worker safe)
        $entries = $this->claimEntries($batchSize, $workerId, $leaseSeconds);

        foreach ($entries as $entry) {
            $permanent = true; // building the event: an unknown type or a malformed payload never succeeds
            try {
                $event = ApprovalEvent::fromOutbox($entry->event_type, $entry->payload ?? [], $entry->tenant_id);
                $permanent = false;
                $this->dispatch($entry, $event);

                $entry->status = 'delivered';
                $entry->save();

                $processed[] = ['id' => $entry->id, 'status' => 'delivered'];
            } catch (\Throwable $e) {
                $entry->attempts++;
                $entry->last_error = mb_substr($e->getMessage(), 0, 1000);

                if ($permanent || $entry->attempts >= $entry->max_attempts) {
                    $entry->status = 'failed';
                } else {
                    $entry->status = 'pending';
                    $entry->claimed_by = null;
                    $entry->claimed_at = null;
                    $entry->lease_expires_at = null;
                    $retryDelay = (int) config('approval-flow.outbox.retry_delay_seconds', 60);
                    $entry->next_retry_at = now()->addSeconds($retryDelay * $entry->attempts);
                }

                $entry->save();

                $processed[] = ['id' => $entry->id, 'status' => 'failed', 'error' => $e->getMessage()];
            }
        }

        return $processed;
    }

    /**
     * Recover expired leases (from crashed workers).
     */
    public function recoverExpiredLeases(): int
    {
        return ApprovalOutbox::where('status', 'processing')
            ->where('lease_expires_at', '<', now())
            ->update([
                'status' => 'pending',
                'claimed_by' => null,
                'claimed_at' => null,
                'lease_expires_at' => null,
            ]);
    }

    /**
     * Claim entries using database-level SKIP LOCKED for parallel worker safety.
     *
     * @return Collection<int, ApprovalOutbox>
     */
    protected function claimEntries(int $batchSize, string $workerId, int $leaseSeconds): Collection
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            // Use raw SKIP LOCKED for true parallel worker safety
            return DB::transaction(function () use ($batchSize, $workerId, $leaseSeconds) {
                $model = new ApprovalOutbox;
                $table = $model->getConnection()->getTablePrefix().$model->getTable(); // raw SQL needs the connection's table prefix
                $now = now();
                $leaseExpiry = now()->addSeconds($leaseSeconds);

                // SELECT ... FOR UPDATE SKIP LOCKED — non-blocking claim
                $ids = DB::select(
                    "SELECT id FROM {$table}
                     WHERE status = 'pending'
                       AND (next_retry_at IS NULL OR next_retry_at <= ?)
                       AND attempts < max_attempts
                     ORDER BY created_at ASC
                     LIMIT ?
                     FOR UPDATE SKIP LOCKED",
                    [$now, $batchSize]
                );

                if (empty($ids)) {
                    return ApprovalOutbox::query()->whereRaw('1=0')->get();
                }

                $idList = array_column($ids, 'id');
                ApprovalOutbox::whereIn('id', $idList)->update([
                    'status' => 'processing',
                    'claimed_by' => $workerId,
                    'claimed_at' => $now,
                    'lease_expires_at' => $leaseExpiry,
                ]);

                return ApprovalOutbox::whereIn('id', $idList)->get();
            });
        }

        // SQLite fallback (no SKIP LOCKED)
        return DB::transaction(function () use ($batchSize, $workerId, $leaseSeconds) {
            $entries = ApprovalOutbox::retryable()
                ->limit($batchSize)
                ->get();

            if ($entries->isEmpty()) {
                return $entries;
            }

            $ids = $entries->pluck('id')->toArray();
            ApprovalOutbox::whereIn('id', $ids)->update([
                'status' => 'processing',
                'claimed_by' => $workerId,
                'claimed_at' => now(),
                'lease_expires_at' => now()->addSeconds($leaseSeconds),
            ]);

            return ApprovalOutbox::whereIn('id', $ids)->get();
        });
    }

    /**
     * Dispatch an outbox entry as its event class, inside the entry's tenant (TenantResolver::runAs()).
     */
    protected function dispatch(ApprovalOutbox $entry, ApprovalEvent $event): void
    {
        app(TenantResolver::class)->runAs($entry->tenant_id, fn () => event($event));
    }
}
