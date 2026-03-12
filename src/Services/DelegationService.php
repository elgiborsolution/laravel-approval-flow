<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Models\ApprovalDelegation;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use Illuminate\Support\Facades\DB;

class DelegationService
{
    public function __construct(
        protected AuditService $auditService,
        protected AuthorizationService $authorizationService,
    ) {}

    /**
     * Delegate a task to another user.
     */
    public function delegateTask(
        string $taskId,
        string $delegateType,
        string $delegateId,
        ?string $comment = null,
    ): ApprovalTask {
        // Service-level authorization: verify actor is the assigned approver
        $this->authorizationService->authorizeTaskAction($taskId);

        return DB::transaction(function () use ($taskId, $delegateType, $delegateId, $comment) {
            $task = ApprovalTask::where('id', $taskId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($task->state !== 'pending') {
                throw new \RuntimeException("Task {$taskId} is not pending");
            }

            // Verify the step allows delegation
            $step = $task->step;
            if ($step && ! $step->can_delegate) {
                throw new \RuntimeException('This step does not allow delegation');
            }

            // Store original assignee
            $originalType = $task->original_assignee_type ?? $task->assignee_type;
            $originalId = $task->original_assignee_id ?? $task->assignee_id;

            $task->original_assignee_type = $originalType;
            $task->original_assignee_id = $originalId;
            $task->assignee_type = $delegateType;
            $task->assignee_id = $delegateId;
            $task->state = 'delegated';
            $task->acted_at = now();
            $task->comment = $comment;
            $task->save();

            // Create a new pending task for the delegate
            $newTask = $task->replicate();
            $newTask->id = \Illuminate\Support\Str::uuid()->toString();
            $newTask->state = 'pending';
            $newTask->acted_at = null;
            $newTask->comment = null;
            $newTask->assignee_type = $delegateType;
            $newTask->assignee_id = $delegateId;
            $newTask->original_assignee_type = $originalType;
            $newTask->original_assignee_id = $originalId;
            $newTask->save();

            // Audit log
            $instance = $task->instance;
            if ($instance) {
                $this->auditService->log(
                    instance: $instance,
                    action: 'delegated',
                    statusFrom: 'pending',
                    statusTo: 'pending',
                    taskId: $task->id,
                    comment: $comment,
                    metadata: [
                        'delegate_to_type' => $delegateType,
                        'delegate_to_id' => $delegateId,
                        'new_task_id' => $newTask->id,
                    ],
                );
            }

            return $newTask;
        });
    }

    /**
     * Create a delegation record (standing delegation for absence/leave).
     */
    public function createDelegation(
        string $delegatorType,
        string $delegatorId,
        string $delegateType,
        string $delegateId,
        string $validFrom,
        ?string $validUntil = null,
        ?string $module = null,
        ?string $reason = null,
        ?string $tenantId = null,
    ): ApprovalDelegation {
        return ApprovalDelegation::create([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'delegator_type' => $delegatorType,
            'delegator_id' => $delegatorId,
            'delegate_type' => $delegateType,
            'delegate_id' => $delegateId,
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
            'module' => $module,
            'reason' => $reason,
            'is_active' => true,
        ]);
    }

    /**
     * Find active delegate for a delegator.
     */
    public function findActiveDelegate(
        string $delegatorType,
        string $delegatorId,
        ?string $module = null,
        ?string $tenantId = null,
    ): ?ApprovalDelegation {
        return ApprovalDelegation::active()
            ->where('delegator_type', $delegatorType)
            ->where('delegator_id', $delegatorId)
            ->when($module, fn ($q) => $q->where(function ($q2) use ($module) {
                $q2->where('module', $module)->orWhereNull('module');
            }))
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderByRaw('module IS NULL ASC') // Module-specific first
            ->first();
    }
}
