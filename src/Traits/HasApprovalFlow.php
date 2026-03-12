<?php

namespace ESolution\ApprovalFlow\Traits;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Add to any Eloquent model that can be submitted for approval.
 *
 * Usage:
 *   class Invoice extends Model {
 *       use HasApprovalFlow;
 *   }
 */
trait HasApprovalFlow
{
    /**
     * Get all approval instances for this model.
     *
     * @return MorphMany<ApprovalInstance, $this>
     */
    public function approvalInstances(): MorphMany
    {
        return $this->morphMany(ApprovalInstance::class, 'approvable');
    }

    /**
     * Get the currently pending approval instance, if any.
     */
    public function pendingApproval(): ?ApprovalInstance
    {
        return $this->approvalInstances()->where('state', 'pending')->first();
    }

    /**
     * Check if this model has a pending approval.
     */
    public function hasPendingApproval(): bool
    {
        return $this->approvalInstances()->where('state', 'pending')->exists();
    }

    /**
     * Get the latest approval instance.
     */
    public function latestApproval(): ?ApprovalInstance
    {
        return $this->approvalInstances()->latest()->first();
    }
}
