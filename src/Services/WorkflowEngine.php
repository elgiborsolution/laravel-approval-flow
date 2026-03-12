<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Exceptions\ConcurrentModificationException;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkflowEngine
{
    public function __construct(
        protected AuditService $auditService,
        protected ConfigResolver $configResolver,
        protected RuleEngine $ruleEngine,
        protected AuthorizationService $authorizationService,
        protected ?ApprovableStateDriver $stateDriver = null,
        protected ?IdentityResolver $identityResolver = null,
    ) {}

    /**
     * Check if an action requires approval.
     */
    public function checkApprovalRequired(
        string $module,
        string $action,
        array $data = [],
        array $detailData = [],
        ?string $tenantId = null
    ): array {
        $mode = $this->configResolver->resolveMode($tenantId, $module);

        if ($mode === 'none') {
            return ['required' => false, 'mode' => 'none'];
        }

        $rule = $this->ruleEngine->evaluate($module, $action, $data, $detailData, $tenantId);

        if (! $rule) {
            return ['required' => false, 'mode' => $mode];
        }

        return [
            'required' => true,
            'mode' => $mode,
            'rule_id' => $rule->id,
            'workflow_id' => $rule->workflow_id,
        ];
    }

    /**
     * Submit a new approval request.
     */
    public function submit(
        string $module,
        string $approvableType,
        string $approvableId,
        ?string $workflowId = null,
        ?string $ruleId = null,
        array $metadata = [],
        ?string $tenantId = null,
    ): ApprovalInstance {
        // Resolve the workflow
        $workflow = $workflowId
            ? ApprovalWorkflow::findOrFail($workflowId)
            : $this->resolveDefaultWorkflow($module, $tenantId);

        $firstStep = $workflow->steps()->orderBy('order')->firstOrFail();

        return DB::transaction(function () use (
            $tenantId, $approvableType, $approvableId,
            $workflow, $firstStep, $ruleId, $metadata
        ) {
            // Create instance
            $instance = ApprovalInstance::create([
                'id' => Str::uuid()->toString(),
                'tenant_id' => $tenantId,
                'approvable_type' => $approvableType,
                'approvable_id' => $approvableId,
                'workflow_id' => $workflow->id,
                'rule_id' => $ruleId,
                'current_step_id' => $firstStep->id,
                'state' => 'pending',
                'submitted_by_type' => $this->identityResolver?->getActorType() ?? 'system',
                'submitted_by_id' => $this->identityResolver?->getActorId() ?? 'system',
                'metadata' => $metadata,
            ]);

            // Create first task(s) for step 1
            $this->createTasksForStep($instance, $firstStep, $tenantId);

            // Log the submission
            $this->auditService->log(
                instance: $instance,
                action: 'submitted',
                statusFrom: 'none',
                statusTo: 'pending',
            );

            // Update approvable model status
            $this->stateDriver?->setStatus($approvableType, $approvableId, 'pending_approval');

            // Queue notification
            $this->enqueueOutbox($instance, 'approval.submitted', $tenantId);

            return $instance;
        });
    }

    /**
     * Approve a task with optimistic concurrency control.
     */
    public function approve(
        string $taskId,
        ?string $comment = null,
        ?string $idempotencyKey = null,
        ?string $tenantId = null,
    ): ApprovalTask {
        // Service-level authorization: verify actor is the assigned approver
        $this->authorizationService->authorizeTaskAction($taskId);

        return DB::transaction(function () use ($taskId, $comment, $idempotencyKey, $tenantId) {
            // Resolve the task's instance_id early for correct idempotency scope
            $taskInstance = ApprovalTask::select('instance_id')->where('id', $taskId)->first();

            // Idempotency check (scoped to instance to match DB unique constraint)
            if ($idempotencyKey && $taskInstance) {
                $existing = $this->findByIdempotencyKey($idempotencyKey, $tenantId, $taskInstance->instance_id);
                if ($existing) {
                    return $existing;
                }
            }

            // Lock and verify task
            $task = ApprovalTask::where('id', $taskId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($task->state !== 'pending') {
                throw new \RuntimeException("Task {$taskId} is not pending (current state: {$task->state})");
            }

            // Update task
            $task->state = 'approved';
            $task->acted_at = now();
            $task->comment = $comment;
            if ($idempotencyKey) {
                $task->idempotency_key = $idempotencyKey;
                $task->idempotency_expires_at = now()->addHours(24);
            }
            $task->save();

            // Version-guarded instance update
            $instance = ApprovalInstance::where('id', $task->instance_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->auditService->log(
                instance: $instance,
                action: 'approved',
                statusFrom: $instance->state,
                statusTo: 'pending', // May change below
                taskId: $task->id,
                comment: $comment,
            );

            // Check if all tasks for current step are done
            if ($this->isStepComplete($instance)) {
                $nextStep = $this->getNextStep($instance);

                if ($nextStep) {
                    // Advance to next step
                    $this->advanceInstance($instance, $nextStep->id);
                    $this->createTasksForStep($instance, $nextStep, $tenantId);
                    $this->enqueueOutbox($instance, 'approval.step_advanced', $tenantId);
                } else {
                    // Final step — workflow complete
                    $this->completeInstance($instance);
                    $this->enqueueOutbox($instance, 'approval.completed', $tenantId);
                }
            }

            return $task->fresh();
        });
    }

    /**
     * Reject a task.
     */
    public function reject(
        string $taskId,
        ?string $comment = null,
        ?string $idempotencyKey = null,
        ?string $tenantId = null,
    ): ApprovalTask {
        // Service-level authorization: verify actor is the assigned approver
        $this->authorizationService->authorizeTaskAction($taskId);

        return DB::transaction(function () use ($taskId, $comment, $idempotencyKey, $tenantId) {
            // Resolve the task's instance_id early for correct idempotency scope
            $taskInstance = ApprovalTask::select('instance_id')->where('id', $taskId)->first();

            // Idempotency check (scoped to instance to match DB unique constraint)
            if ($idempotencyKey && $taskInstance) {
                $existing = $this->findByIdempotencyKey($idempotencyKey, $tenantId, $taskInstance->instance_id);
                if ($existing) {
                    return $existing;
                }
            }

            $task = ApprovalTask::where('id', $taskId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($task->state !== 'pending') {
                throw new \RuntimeException("Task {$taskId} is not pending (current state: {$task->state})");
            }

            $task->state = 'rejected';
            $task->acted_at = now();
            $task->comment = $comment;
            if ($idempotencyKey) {
                $task->idempotency_key = $idempotencyKey;
                $task->idempotency_expires_at = now()->addHours(24);
            }
            $task->save();

            $instance = ApprovalInstance::where('id', $task->instance_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->auditService->log(
                instance: $instance,
                action: 'rejected',
                statusFrom: $instance->state,
                statusTo: 'rejected',
                taskId: $task->id,
                comment: $comment,
            );

            // Handle rejection routing
            $this->handleRejection($instance, $task, $tenantId);

            return $task->fresh();
        });
    }

    /**
     * Cancel an approval instance.
     */
    public function cancel(string $instanceId, ?string $comment = null): ApprovalInstance
    {
        // Service-level authorization: verify actor is submitter or assignee
        $this->authorizationService->authorizeCancelAction($instanceId);

        return DB::transaction(function () use ($instanceId, $comment) {
            $instance = ApprovalInstance::where('id', $instanceId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $instance->isPending()) {
                throw new \RuntimeException("Instance {$instanceId} is not pending");
            }

            // Cancel all pending tasks
            $instance->tasks()->where('state', 'pending')->update([
                'state' => 'expired',
                'acted_at' => now(),
            ]);

            $previousState = $instance->state;
            $this->updateInstanceVersion($instance, ['state' => 'cancelled']);

            $this->auditService->log(
                instance: $instance,
                action: 'cancelled',
                statusFrom: $previousState,
                statusTo: 'cancelled',
                comment: $comment,
            );

            $this->stateDriver?->setStatus(
                $instance->approvable_type,
                $instance->approvable_id,
                'cancelled'
            );

            return $instance->fresh();
        });
    }

    /**
     * Get the approval status for an instance.
     */
    public function getStatus(string $instanceId): array
    {
        // Service-level authorization: verify tenant-scoped read access
        $this->authorizationService->authorizeInstanceRead($instanceId);

        $instance = ApprovalInstance::with(['workflow', 'currentStep', 'tasks'])->findOrFail($instanceId);

        return [
            'instance_id' => $instance->id,
            'state' => $instance->state,
            'workflow' => $instance->workflow?->name,
            'current_step' => $instance->currentStep?->name,
            'version' => $instance->version,
            'tasks' => $instance->tasks->map(fn (ApprovalTask $t) => [
                'id' => $t->id,
                'step_id' => $t->step_id,
                'assignee_type' => $t->assignee_type,
                'assignee_id' => $t->assignee_id,
                'state' => $t->state,
                'acted_at' => $t->acted_at?->toIso8601String(),
            ]),
        ];
    }

    /**
     * Get pending tasks for an approver.
     */
    public function getPendingTasks(string $actorType, string $actorId, ?string $tenantId = null): \Illuminate\Database\Eloquent\Collection
    {
        return ApprovalTask::pending()
            ->where('assignee_type', $actorType)
            ->where('assignee_id', $actorId)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->with(['instance', 'step'])
            ->get();
    }

    // ──────────────────────────────────────────────────────
    // Internal helpers
    // ──────────────────────────────────────────────────────

    protected function createTasksForStep(ApprovalInstance $instance, ApprovalWorkflowStep $step, ?string $tenantId): void
    {
        $resolverKey = $step->resolver_key;
        $resolvers = config('approval-flow.approver_resolvers', []);

        if (! isset($resolvers[$resolverKey])) {
            throw new \RuntimeException("Approver resolver '{$resolverKey}' not registered");
        }

        $resolver = app($resolvers[$resolverKey]);
        $approvers = $resolver->resolve($step->resolver_params ?? [], $tenantId);

        foreach ($approvers as $approver) {
            ApprovalTask::create([
                'id' => Str::uuid()->toString(),
                'tenant_id' => $tenantId,
                'instance_id' => $instance->id,
                'step_id' => $step->id,
                'assignee_type' => $approver['type'],
                'assignee_id' => $approver['id'],
                'state' => 'pending',
                'due_at' => $this->calculateDueDate($step),
            ]);
        }
    }

    protected function isStepComplete(ApprovalInstance $instance): bool
    {
        $currentStep = $instance->currentStep;
        if (! $currentStep) {
            return false;
        }

        $pendingTasks = ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $currentStep->id)
            ->where('state', 'pending')
            ->count();

        if ($currentStep->approval_type === 'any') {
            // Any one approver is enough — check if at least one approved
            $approvedCount = ApprovalTask::where('instance_id', $instance->id)
                ->where('step_id', $currentStep->id)
                ->where('state', 'approved')
                ->count();

            return $approvedCount > 0;
        }

        // All approvers must approve
        return $pendingTasks === 0;
    }

    protected function getNextStep(ApprovalInstance $instance): ?ApprovalWorkflowStep
    {
        $currentStep = $instance->currentStep;
        if (! $currentStep) {
            return null;
        }

        return ApprovalWorkflowStep::where('workflow_id', $instance->workflow_id)
            ->where('order', '>', $currentStep->order)
            ->orderBy('order')
            ->first();
    }

    protected function advanceInstance(ApprovalInstance $instance, string $nextStepId): void
    {
        $this->updateInstanceVersion($instance, ['current_step_id' => $nextStepId]);
    }

    protected function completeInstance(ApprovalInstance $instance): void
    {
        $this->updateInstanceVersion($instance, [
            'state' => 'approved',
            'current_step_id' => null,
        ]);

        $this->stateDriver?->setStatus(
            $instance->approvable_type,
            $instance->approvable_id,
            'approved'
        );
    }

    protected function handleRejection(ApprovalInstance $instance, ApprovalTask $task, ?string $tenantId): void
    {
        $workflow = $instance->workflow;
        $rejectionTarget = $workflow?->rejection_target ?? 'draft';

        match ($rejectionTarget) {
            'draft' => $this->rejectToDraft($instance),
            'previous_step' => $this->rejectToPreviousStep($instance, $tenantId),
            'specific_step' => $this->rejectToSpecificStep($instance, $workflow?->rejection_step_id, $tenantId),
            default => $this->rejectToDraft($instance),
        };
    }

    protected function rejectToDraft(ApprovalInstance $instance): void
    {
        $this->updateInstanceVersion($instance, [
            'state' => 'rejected',
            'current_step_id' => null,
        ]);

        $this->stateDriver?->setStatus(
            $instance->approvable_type,
            $instance->approvable_id,
            'rejected'
        );
    }

    protected function rejectToPreviousStep(ApprovalInstance $instance, ?string $tenantId): void
    {
        $currentStep = $instance->currentStep;
        if (! $currentStep) {
            $this->rejectToDraft($instance);

            return;
        }

        $previousStep = ApprovalWorkflowStep::where('workflow_id', $instance->workflow_id)
            ->where('order', '<', $currentStep->order)
            ->orderByDesc('order')
            ->first();

        if (! $previousStep) {
            $this->rejectToDraft($instance);

            return;
        }

        $this->updateInstanceVersion($instance, ['current_step_id' => $previousStep->id]);
        $this->createTasksForStep($instance, $previousStep, $tenantId);
    }

    protected function rejectToSpecificStep(ApprovalInstance $instance, ?string $stepId, ?string $tenantId): void
    {
        if (! $stepId) {
            $this->rejectToDraft($instance);

            return;
        }

        $step = ApprovalWorkflowStep::find($stepId);
        if (! $step) {
            $this->rejectToDraft($instance);

            return;
        }

        $this->updateInstanceVersion($instance, ['current_step_id' => $step->id]);
        $this->createTasksForStep($instance, $step, $tenantId);
    }

    /**
     * Version-guarded instance update (optimistic locking).
     *
     * @throws ConcurrentModificationException
     */
    protected function updateInstanceVersion(ApprovalInstance $instance, array $updates): void
    {
        $updated = ApprovalInstance::where('id', $instance->id)
            ->where('version', $instance->version)
            ->update(array_merge($updates, [
                'version' => $instance->version + 1,
                'updated_at' => now(),
            ]));

        if ($updated === 0) {
            throw new ConcurrentModificationException('Instance was modified concurrently');
        }

        $instance->refresh();
    }

    protected function calculateDueDate(ApprovalWorkflowStep $step): ?\Carbon\Carbon
    {
        $slaRule = $step->slaRules()->where('is_active', true)->orderBy('priority')->first();

        return $slaRule ? now()->addHours($slaRule->duration_hours) : null;
    }

    protected function findByIdempotencyKey(string $key, ?string $tenantId, ?string $instanceId = null): ?ApprovalTask
    {
        return ApprovalTask::where('idempotency_key', $key)
            ->where(function ($q) use ($tenantId) {
                $tenantId ? $q->where('tenant_id', $tenantId) : $q->whereNull('tenant_id');
            })
            ->when($instanceId, fn ($q) => $q->where('instance_id', $instanceId))
            ->where('idempotency_expires_at', '>', now())
            ->first();
    }

    protected function resolveDefaultWorkflow(string $module, ?string $tenantId): ApprovalWorkflow
    {
        // 1. Try to find a workflow explicitly linked via a rule for this module
        $ruleLinked = \ESolution\ApprovalFlow\Models\ApprovalRule::where('module', $module)
            ->where('status', 'active')
            ->whereNotNull('workflow_id')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('priority')
            ->first();

        if ($ruleLinked?->workflow_id) {
            $workflow = ApprovalWorkflow::active()->find($ruleLinked->workflow_id);
            if ($workflow) {
                return $workflow;
            }
        }

        // 2. Try slug-based match: workflows named after the module
        $baseQuery = ApprovalWorkflow::active()
            ->where(function ($q) use ($module) {
                $q->where('slug', $module)
                    ->orWhere('slug', 'LIKE', "{$module}-%");
            });

        if ($tenantId) {
            $workflow = $baseQuery->clone()->where('tenant_id', $tenantId)->first();
            if ($workflow) {
                return $workflow;
            }
        }

        $workflow = $baseQuery->clone()->whereNull('tenant_id')->first();
        if ($workflow) {
            return $workflow;
        }

        // 3. Last resort: any active workflow for this tenant (fallback)
        $fallback = ApprovalWorkflow::active()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id'))
            ->first();

        if ($fallback) {
            return $fallback;
        }

        throw new \RuntimeException("No active workflow found for module '{$module}'");
    }

    protected function enqueueOutbox(ApprovalInstance $instance, string $eventType, ?string $tenantId): void
    {
        if (! config('approval-flow.outbox.enabled', true)) {
            return;
        }

        ApprovalOutbox::create([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'event_type' => $eventType,
            'payload' => [
                'instance_id' => $instance->id,
                'approvable_type' => $instance->approvable_type,
                'approvable_id' => $instance->approvable_id,
                'state' => $instance->state,
                'current_step_id' => $instance->current_step_id,
            ],
            'max_attempts' => config('approval-flow.outbox.max_attempts', 3),
        ]);
    }
}
