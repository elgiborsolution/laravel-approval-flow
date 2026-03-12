<?php

namespace ESolution\ApprovalFlow\Contracts;

interface ApprovableStateDriver
{
    /**
     * Get the current status value from the approvable model.
     */
    public function getStatus(string $approvableType, string $approvableId): ?string;

    /**
     * Update the status value on the approvable model.
     */
    public function setStatus(string $approvableType, string $approvableId, string $status): void;
}
