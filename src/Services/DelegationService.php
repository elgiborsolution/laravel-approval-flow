<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Exceptions\ApprovalActionException;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalDelegation;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Support\ApproverTenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
            // Same lock order as WorkflowEngine (instance, then task)
            $instanceId = ApprovalTask::where('id', $taskId)->value('instance_id');
            $instance = ApprovalInstance::where('id', $instanceId)->lockForUpdate()->firstOrFail();

            $task = ApprovalTask::where('id', $taskId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($task->state !== 'pending') {
                throw ApprovalActionException::taskNotActionable("Task {$taskId} is not pending");
            }

            if ($this->authorizationService->isSelfApproval($instance, $delegateType, $delegateId)) {
                throw new UnauthorizedActionException('A task cannot be delegated to the requester of the approval.');
            }

            // One person must not hold two tasks of the same step (would satisfy an "all" step twice)
            $alreadyInStep = ApprovalTask::where('instance_id', $instance->id)
                ->where('step_id', $task->step_id)
                ->where('state', '!=', 'expired')
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('assignee_type', $delegateType)->where('assignee_id', $delegateId))
                    ->orWhere(fn ($q) => $q->where('original_assignee_type', $delegateType)->where('original_assignee_id', $delegateId)))
                ->exists();
            if ($alreadyInStep) {
                throw new UnauthorizedActionException('The delegate already has a task in this step.', 422);
            }

            $this->assertDelegateInTenant($delegateType, $delegateId, $instance->tenant_id);

            // Verify the step allows delegation
            $step = $task->step;
            if ($step && ! $step->can_delegate) {
                throw ApprovalActionException::taskNotActionable('This step does not allow delegation');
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
            $newTask->id = Str::uuid()->toString();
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
     * The delegate must be an existing user (default guard's user provider) not positively in another
     * tenant (TenantResolver::forUser()/allows(), the same rule as ApproverTenancy::filter()).
     */
    protected function assertDelegateInTenant(string $type, string $id, ?string $tenantId): void
    {
        $provider = config('auth.guards.'.config('auth.defaults.guard').'.provider', 'users');
        $user = $type === 'user' ? Auth::createUserProvider($provider)?->retrieveById($id) : null;

        if (! $user) {
            throw new UnauthorizedActionException('Delegate not found.', 422);
        }

        if ($tenantId !== null && ApproverTenancy::isForeign($user, $tenantId)) {
            throw new UnauthorizedActionException('Delegate not found.', 422);
        }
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
            'id' => Str::uuid()->toString(),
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
