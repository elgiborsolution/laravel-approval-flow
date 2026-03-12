<?php

namespace ESolution\ApprovalFlow\Contracts;

use Carbon\Carbon;

interface AuditAnchor
{
    /**
     * Anchor a batch of audit log entries to an external tamper-proof store.
     *
     * @param  string  $batchId  UUID of the checkpoint/batch
     * @param  string  $batchHash  SHA-256 of concatenated entry_hashes
     * @param  Carbon  $windowStart  Batch time window start
     * @param  Carbon  $windowEnd  Batch time window end
     * @return string External anchor reference (e.g., KMS key ARN, WORM URL)
     */
    public function anchor(string $batchId, string $batchHash, Carbon $windowStart, Carbon $windowEnd): string;

    /**
     * Verify the integrity of a previously anchored batch.
     *
     * @param  string  $anchorRef  Reference returned by anchor()
     * @param  string  $batchHash  Expected hash to verify against
     * @return bool True if the anchor is valid
     */
    public function verify(string $anchorRef, string $batchHash): bool;
}
