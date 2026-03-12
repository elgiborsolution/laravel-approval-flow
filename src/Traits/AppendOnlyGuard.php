<?php

namespace ESolution\ApprovalFlow\Traits;

use ESolution\ApprovalFlow\Exceptions\AppendOnlyViolation;

trait AppendOnlyGuard
{
    public static function bootAppendOnlyGuard(): void
    {
        static::updating(function ($model) {
            // Allow anchoring updates (batch_id, anchor_ref only)
            if (app()->bound('approval.anchoring_active') && app('approval.anchoring_active')) {
                $allowed = ['batch_id', 'anchor_ref'];
                $changed = array_keys($model->getDirty());
                $forbidden = array_diff($changed, $allowed);
                if (! empty($forbidden)) {
                    throw new AppendOnlyViolation(
                        'Only batch_id and anchor_ref may be updated during anchoring. '
                        .'Forbidden: '.implode(', ', $forbidden)
                    );
                }

                return; // Allow anchoring update
            }
            throw new AppendOnlyViolation('approval_logs is append-only');
        });

        static::deleting(function () {
            if (! app()->bound('approval.retention_active') || ! app('approval.retention_active')) {
                throw new AppendOnlyViolation('approval_logs deletion only via retention service');
            }
        });
    }
}
