<?php

namespace ESolution\ApprovalFlow\Contracts;

/**
 * Implement on an approvable model to control the data that approval rules
 * are evaluated against. Without it, the model's attributes are used.
 */
interface ProvidesApprovalData
{
    /** Header fields for 'field' / 'field_detail' rule conditions. */
    public function approvalData(): array;

    /** Detail lines (list of arrays) for 'field_detail' rule conditions. */
    public function approvalDetailData(): array;
}
