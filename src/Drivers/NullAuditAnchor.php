<?php

namespace ESolution\ApprovalFlow\Drivers;

use Carbon\Carbon;
use ESolution\ApprovalFlow\Contracts\AuditAnchor;

/**
 * No-op audit anchor for development/testing.
 * In production, replace with KMS, WORM storage, or blockchain anchor.
 */
class NullAuditAnchor implements AuditAnchor
{
    public function anchor(string $batchId, string $batchHash, Carbon $windowStart, Carbon $windowEnd): string
    {
        // Return a reference that indicates this was not externally anchored
        return "null-anchor:{$batchId}";
    }

    public function verify(string $anchorRef, string $batchHash): bool
    {
        // Null anchor always verifies true (no external validation)
        return true;
    }
}
