<?php

namespace ESolution\ApprovalFlow\Services;

use Carbon\Carbon;
use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Exceptions\ApprovalActionException;
use ESolution\ApprovalFlow\Exceptions\ConcurrentModificationException;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalLog;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Support\ApproverTenancy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
            ? $this->resolveRequestedWorkflow($module, $workflowId, $ruleId, $tenantId)
            : $this->resolveDefaultWorkflow($module, $tenantId);

        $firstStep = $workflow->steps()->orderBy('order')->firstOrFail();

        // A request returned for revision continues through resubmit(), never a second instance.
        if (ApprovalInstance::where('approvable_type', $approvableType)->where('approvable_id', $approvableId)
            ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId))
            ->where('state', 'returned')->exists()) {
            throw ApprovalActionException::returnedUseResubmit();
        }
        $this->assertResubmitBudget($approvableType, $approvableId, $tenantId, $firstStep->setRelation('workflow', $workflow));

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
     *
     * @param  array<string, mixed>  $checklist  2.1: {item key: {valid: bool, note?: string}}; every required item of the step must be valid
     */
    public function approve(
        string $taskId,
        ?string $comment = null,
        ?string $idempotencyKey = null,
        ?string $tenantId = null,
        array $checklist = [],
    ): ApprovalTask {
        // Service-level authorization: verify actor is the assigned approver
        $this->authorizationService->authorizeTaskAction($taskId);

        $instanceId = $this->instanceIdOf($taskId);

        return $this->guardConflicts(fn () => DB::transaction(function () use ($taskId, $comment, $idempotencyKey, $tenantId, $checklist, $instanceId) {
            [$task, $instance, $existing] = $this->lockForAction($taskId, $idempotencyKey, $tenantId, $instanceId);
            if ($existing) {
                return $existing;
            }
            $checklist = $this->validateActionInput($this->stepOf($task), 'approve', $comment, $checklist);

            // Update task
            $this->markTask($task, 'approved', $comment, $idempotencyKey, $checklist);

            $this->auditService->log(
                instance: $instance,
                action: 'approved',
                statusFrom: $instance->state,
                statusTo: 'pending', // May change below
                taskId: $task->id,
                comment: $comment,
                metadata: $checklist ? ['checklist' => $checklist] : [],
            );

            // Check if all tasks for current step are done (counted under the instance lock)
            if ($this->isStepComplete($instance)) {
                $this->expirePendingTasks($instance);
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
        }));
    }

    /**
     * Reject a task.
     *
     * @param  array<string, mixed>  $checklist  2.1: optional review checklist (items may be invalid)
     */
    public function reject(
        string $taskId,
        ?string $comment = null,
        ?string $idempotencyKey = null,
        ?string $tenantId = null,
        array $checklist = [],
    ): ApprovalTask {
        // Service-level authorization: verify actor is the assigned approver
        $this->authorizationService->authorizeTaskAction($taskId);

        $instanceId = $this->instanceIdOf($taskId);

        return $this->guardConflicts(fn () => DB::transaction(function () use ($taskId, $comment, $idempotencyKey, $tenantId, $checklist, $instanceId) {
            [$task, $instance, $existing] = $this->lockForAction($taskId, $idempotencyKey, $tenantId, $instanceId);
            if ($existing) {
                return $existing;
            }
            $step = $this->stepOf($task);
            $checklist = $this->validateActionInput($step, 'reject', $comment, $checklist);

            $this->markTask($task, 'rejected', $comment, $idempotencyKey, $checklist);

            $this->auditService->log(
                instance: $instance,
                action: 'rejected',
                statusFrom: $instance->state,
                statusTo: 'rejected',
                taskId: $task->id,
                comment: $comment,
                metadata: $checklist ? ['checklist' => $checklist] : [],
            );

            // Siblings of the rejected step must not stay actionable
            $this->expirePendingTasks($instance);

            // Handle rejection routing
            $this->handleRejection($instance, $task, $tenantId);

            $this->enqueueOutbox($instance, 'approval.rejected', $tenantId, $this->actionPayload($instance, $step, $comment, $checklist));

            return $task->fresh();
        }));
    }

    /**
     * 2.1: return the request to the requester for revision (step option `allow_return`). The instance
     * becomes `returned`, the approvable's status column gets config `returned_status`, and the
     * requester continues with resubmit().
     *
     * @param  array<string, mixed>  $checklist
     *
     * @throws ApprovalActionException APPROVAL_RETURN_NOT_ALLOWED
     * @throws ValidationException missing reason (reason_required_on_return) or bad checklist
     */
    public function returnForRevision(
        string $taskId,
        ?string $reason = null,
        array $checklist = [],
        ?string $idempotencyKey = null,
        ?string $tenantId = null,
    ): ApprovalTask {
        $this->authorizationService->authorizeTaskAction($taskId);

        $instanceId = $this->instanceIdOf($taskId);

        return $this->guardConflicts(fn () => DB::transaction(function () use ($taskId, $reason, $checklist, $idempotencyKey, $tenantId, $instanceId) {
            [$task, $instance, $existing] = $this->lockForAction($taskId, $idempotencyKey, $tenantId, $instanceId);
            if ($existing) {
                return $existing;
            }
            $step = $this->stepOf($task);
            if (! $step->option('allow_return', false)) {
                throw ApprovalActionException::returnNotAllowed();
            }
            $checklist = $this->validateActionInput($step, 'return', $reason, $checklist);

            $this->markTask($task, 'returned', $reason, $idempotencyKey, $checklist);
            $this->auditService->log(
                instance: $instance,
                action: 'returned',
                statusFrom: $instance->state,
                statusTo: 'returned',
                taskId: $task->id,
                comment: $reason,
                metadata: $checklist ? ['checklist' => $checklist] : [],
            );
            $this->expirePendingTasks($instance);
            $this->updateInstanceVersion($instance, ['state' => 'returned']);
            $this->stateDriver?->setStatus($instance->approvable_type, $instance->approvable_id, (string) config('approval-flow.returned_status', 'returned'));
            $this->enqueueOutbox($instance, 'approval.returned', $tenantId, $this->actionPayload($instance, $step, $reason, $checklist));

            return $task->fresh();
        }));
    }

    /**
     * 2.1: the requester resubmits a returned request. It restarts at the returned step, or at the
     * first step when `resubmit_to` is `first_step`; at most `max_resubmits` times.
     *
     * @throws ApprovalActionException APPROVAL_NOT_RETURNED (409), APPROVAL_RESUBMIT_LIMIT (422)
     */
    public function resubmit(string $instanceId, ?string $comment = null, ?string $tenantId = null): ApprovalInstance
    {
        $this->authorizationService->authorizeResubmit($instanceId);

        return $this->guardConflicts(fn () => DB::transaction(function () use ($instanceId, $comment, $tenantId) {
            $instance = ApprovalInstance::where('id', $instanceId)->lockForUpdate()->firstOrFail();
            if ($instance->state !== 'returned') {
                throw ApprovalActionException::notReturned();
            }

            $returnedStep = $instance->currentStep()->with('workflow')->firstOrFail();
            $max = static::maxResubmits($returnedStep);
            if (static::resubmitCount($instance) >= $max) {
                throw ApprovalActionException::resubmitLimit($max);
            }
            $target = $returnedStep->option('resubmit_to', config('approval-flow.resubmit.restart_at', 'returned_step')) === 'first_step'
                ? ApprovalWorkflowStep::where('workflow_id', $instance->workflow_id)->orderBy('order')->firstOrFail()
                : $returnedStep;

            $this->updateInstanceVersion($instance, ['state' => 'pending', 'current_step_id' => $target->id]);
            $this->auditService->log(
                instance: $instance,
                action: 'resubmitted',
                statusFrom: 'returned',
                statusTo: 'pending',
                comment: $comment,
                metadata: ['step_id' => $target->id],
            );
            $tenantId ??= $instance->tenant_id;
            $this->createTasksForStep($instance, $target, $tenantId);
            $this->stateDriver?->setStatus($instance->approvable_type, $instance->approvable_id, 'pending_approval');
            $this->enqueueOutbox($instance, 'approval.resubmitted', $tenantId, $this->actionPayload($instance, $target, $comment, []));

            return $instance->fresh();
        }));
    }

    /**
     * Maps a concurrent write (version check) to a 409 the client can retry on.
     *
     * @template T
     *
     * @param  \Closure(): T  $action
     * @return T
     */
    protected function guardConflicts(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (ConcurrentModificationException $e) {
            throw ApprovalActionException::conflict('The request was changed concurrently; reload and retry.', $e);
        }
    }

    /**
     * A record whose last request was cancelled while returned may only be submitted again while it is
     * under the resubmit limit (otherwise cancel + submit would bypass it).
     */
    protected function assertResubmitBudget(string $approvableType, string $approvableId, ?string $tenantId, ApprovalWorkflowStep $firstStep): void
    {
        $last = ApprovalInstance::where('approvable_type', $approvableType)->where('approvable_id', $approvableId)
            ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($last === null || $last->state !== 'cancelled'
            || ! ApprovalLog::where('instance_id', $last->id)->where('action', 'cancelled')->where('status_from', 'returned')->exists()) {
            return;
        }
        $max = static::maxResubmits($firstStep);
        if (static::resubmitCount($last) >= $max) {
            throw ApprovalActionException::resubmitLimit($max);
        }
    }

    /** Resubmits allowed for the request at this step (step/workflow `max_resubmits`, else config `resubmit.max`). */
    public static function maxResubmits(ApprovalWorkflowStep $step): int
    {
        return (int) $step->option('max_resubmits', config('approval-flow.resubmit.max', 5));
    }

    /**
     * Resubmits used in the record's current approval cycle: the request and the requests cancelled
     * while returned before it, back to the record's last approved or rejected request. Counts resubmits
     * plus cancels while returned (so cancel + submit again cannot reset the limit), from the
     * append-only log.
     */
    public static function resubmitCount(ApprovalInstance $instance): int
    {
        $chain = [];
        $instances = ApprovalInstance::where('approvable_type', $instance->approvable_type)
            ->where('approvable_id', $instance->approvable_id)
            ->where(fn ($q) => $instance->tenant_id === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $instance->tenant_id))
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'state']);
        foreach ($instances as $row) {
            $chain[] = $row->id;
            if ($row->id === $instance->id) {
                break;
            }
            if (in_array($row->state, ['approved', 'rejected'], true)) {
                $chain = [];
            }
        }

        return ApprovalLog::whereIn('instance_id', $chain)
            ->where(fn ($q) => $q->where('action', 'resubmitted')->orWhere(fn ($q) => $q->where('action', 'cancelled')->where('status_from', 'returned')))
            ->count();
    }

    /**
     * Cancel an approval instance.
     */
    public function cancel(string $instanceId, ?string $comment = null): ApprovalInstance
    {
        // Service-level authorization: verify actor is submitter or assignee
        $this->authorizationService->authorizeCancelAction($instanceId);

        return $this->guardConflicts(fn () => DB::transaction(function () use ($instanceId, $comment) {
            $instance = ApprovalInstance::where('id', $instanceId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($instance->state, ['pending', 'returned'], true)) {
                throw ApprovalActionException::conflict("Instance {$instanceId} is not pending");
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
        }));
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
    public function getPendingTasks(string $actorType, string $actorId, ?string $tenantId = null): Collection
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

    /**
     * Lock the instance row first (serializes every action on one request so
     * step-completion counts cannot race), then the task, and verify the task
     * is actionable in the current round.
     *
     * Pass $instanceId looked up before the transaction: then the instance lock is the transaction's
     * first statement, so on MySQL (REPEATABLE READ) every later read sees what the previous lock holder
     * committed (a plain read first would pin an older snapshot: stale chain tail / pending count).
     *
     * @return array{0: ?ApprovalTask, 1: ?ApprovalInstance, 2: ?ApprovalTask} [task, instance, idempotent replay]
     */
    protected function lockForAction(string $taskId, ?string $idempotencyKey, ?string $tenantId, ?string $instanceId = null): array
    {
        $instanceId ??= $this->instanceIdOf($taskId);

        $instance = ApprovalInstance::where('id', $instanceId)->lockForUpdate()->firstOrFail();

        // Idempotency check (scoped to instance to match DB unique constraint)
        if ($idempotencyKey && ($existing = $this->findByIdempotencyKey($idempotencyKey, $tenantId, $instanceId))) {
            return [null, null, $existing];
        }

        $task = ApprovalTask::where('id', $taskId)->lockForUpdate()->firstOrFail();

        if ($task->state !== 'pending') {
            throw ApprovalActionException::taskNotActionable("Task {$taskId} is not pending (current state: {$task->state})");
        }

        if (! $instance->isPending() || $task->step_id !== $instance->current_step_id) {
            throw ApprovalActionException::taskNotActionable("Task {$taskId} is no longer actionable");
        }

        return [$task, $instance, null];
    }

    protected function instanceIdOf(string $taskId): string
    {
        $instanceId = ApprovalTask::where('id', $taskId)->value('instance_id');
        if (! $instanceId) {
            throw (new ModelNotFoundException)->setModel(ApprovalTask::class, [$taskId]);
        }

        return (string) $instanceId;
    }

    /**
     * Expire every still-pending task of the instance (on step completion or rejection),
     * so tasks from a finished round can never be acted on or counted later.
     */
    protected function expirePendingTasks(ApprovalInstance $instance): void
    {
        ApprovalTask::where('instance_id', $instance->id)
            ->where('state', 'pending')
            ->update(['state' => 'expired', 'acted_at' => now()]);
    }

    protected function createTasksForStep(ApprovalInstance $instance, ApprovalWorkflowStep $step, ?string $tenantId): void
    {
        $resolverKey = $step->resolver_key;
        $resolvers = config('approval-flow.approver_resolvers', []);

        if (! isset($resolvers[$resolverKey])) {
            throw new \RuntimeException("Approver resolver '{$resolverKey}' not registered");
        }

        $resolver = app($resolvers[$resolverKey]);
        $contextAware = $resolver instanceof ContextAwareApproverResolver;
        $approvers = $contextAware
            ? $resolver->resolveWithContext($step->resolver_params ?? [], ApprovalContext::for($instance, $step, $tenantId))
            : $resolver->resolve($step->resolver_params ?? [], $tenantId);

        // Drop approvers positively in another tenant, whatever the resolver returned (see ApproverTenancy);
        // the requester never gets a task on their own request (unless allow_self_approval)
        $inTenant = ApproverTenancy::filter($approvers, $instance->tenant_id);
        $eligible = array_values(array_filter(
            $inTenant,
            fn ($a) => ! $this->authorizationService->isSelfApproval($instance, (string) $a['type'], (string) $a['id'])
        ));
        // 2.0 resolvers returning nobody keep their old (silent) behaviour; context-aware ones are flagged too.
        if (($approvers || $contextAware) && ! $eligible) {
            $fallback = config('approval-flow.fallback_approver');
            if (is_array($fallback) && isset($fallback['type'], $fallback['id'])
                && ! $this->authorizationService->isSelfApproval($instance, (string) $fallback['type'], (string) $fallback['id'])) {
                $eligible = [['type' => (string) $fallback['type'], 'id' => (string) $fallback['id']]];
            } else {
                // Don't throw: that would roll back the approval that advanced here and trap the request.
                // It stays pending without tasks (cancellable) and someone is told.
                $this->auditService->log(
                    instance: $instance,
                    action: 'needs_attention',
                    statusFrom: $instance->state,
                    statusTo: $instance->state,
                    comment: match (true) {
                        ! $approvers => "No approver resolved for step '{$step->name}'",
                        ! $inTenant => "No approver of the request's tenant for step '{$step->name}'",
                        default => "No eligible approver for step '{$step->name}': the requester is its only approver",
                    },
                );
                $this->enqueueOutbox($instance, 'approval.needs_attention', $tenantId);
            }
        }
        $approvers = $eligible;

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

    /**
     * Called under the instance lock right after a task of the current step was approved.
     * Pending tasks of earlier rounds are always expired on transitions, so only the
     * current round is looked at: "any" is complete with this approval, "all" when
     * nothing in the step is still pending.
     */
    protected function isStepComplete(ApprovalInstance $instance): bool
    {
        $currentStep = $instance->currentStep;
        if (! $currentStep) {
            return false;
        }

        if ($currentStep->approval_type === 'any') {
            return true;
        }

        return ! ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $currentStep->id)
            ->where('state', 'pending')
            ->exists();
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

        $step = ApprovalWorkflowStep::where('workflow_id', $instance->workflow_id)->find($stepId);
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

    protected function calculateDueDate(ApprovalWorkflowStep $step): ?Carbon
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

    /**
     * A caller-supplied workflow must be active and belong to the caller's tenant
     * (or be a system workflow); a supplied rule must belong to the same tenant and
     * module and point at that workflow.
     */
    protected function resolveRequestedWorkflow(string $module, string $workflowId, ?string $ruleId, ?string $tenantId): ApprovalWorkflow
    {
        $workflow = ApprovalWorkflow::active()
            ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id'))
            ->find($workflowId);

        if (! $workflow) {
            throw new UnauthorizedActionException('Workflow not found for this tenant or not active', 422);
        }

        if ($ruleId !== null) {
            $rule = ApprovalRule::where('id', $ruleId)
                ->where('module', $module)
                ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId))
                ->first();

            if (! $rule || (string) $rule->workflow_id !== (string) $workflow->id) {
                throw new UnauthorizedActionException('Rule does not match this module, tenant or workflow', 422);
            }
        }

        return $workflow;
    }

    protected function resolveDefaultWorkflow(string $module, ?string $tenantId): ApprovalWorkflow
    {
        // 1. Try to find a workflow explicitly linked via a rule for this module
        $ruleLinked = ApprovalRule::where('module', $module)
            ->where('status', 'active')
            ->whereNotNull('workflow_id')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id'))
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

    /** @param  array<string, mixed>  $extra  2.1 action fields (actionPayload()) */
    protected function enqueueOutbox(ApprovalInstance $instance, string $eventType, ?string $tenantId, array $extra = []): void
    {
        ApprovalOutbox::enqueue($eventType, [
            'instance_id' => $instance->id,
            'approvable_type' => $instance->approvable_type,
            'approvable_id' => $instance->approvable_id,
            'state' => $instance->state,
            'current_step_id' => $instance->current_step_id,
        ] + $extra, $tenantId);
    }

    /**
     * Payload fields of the 2.1 action events (rejected / returned / resubmitted).
     *
     * @param  array<string, array{valid: bool, note?: string}>  $checklist
     * @return array<string, mixed>
     */
    protected function actionPayload(ApprovalInstance $instance, ApprovalWorkflowStep $step, ?string $reason, array $checklist): array
    {
        return [
            'step_id' => $step->id,
            'step_key' => $step->key(),
            'actor_type' => $this->identityResolver?->getActorType() ?? 'system',
            'actor_id' => $this->identityResolver?->getActorId() ?? 'system',
            'reason' => $reason,
            'checklist' => $checklist,
            'requester_type' => $instance->submitted_by_type,
            'requester_id' => $instance->submitted_by_id,
        ];
    }

    /** The task's step with its workflow (for option() fallbacks). */
    protected function stepOf(ApprovalTask $task): ApprovalWorkflowStep
    {
        return ApprovalWorkflowStep::with('workflow')->findOrFail($task->step_id);
    }

    /** @param  array<string, array{valid: bool, note?: string}>  $checklist */
    protected function markTask(ApprovalTask $task, string $state, ?string $comment, ?string $idempotencyKey, array $checklist): void
    {
        $task->state = $state;
        $task->acted_at = now();
        $task->comment = $comment;
        if ($checklist) {
            $task->metadata = array_merge($task->metadata ?? [], ['checklist' => $checklist]);
        }
        if ($idempotencyKey) {
            $task->idempotency_key = $idempotencyKey;
            $task->idempotency_expires_at = now()->addHours(24);
        }
        $task->save();
    }

    /**
     * 2.1 input rules of a step action: required reason (reason_required_on_reject / _on_return) and
     * the review checklist ({key: {valid: bool, note?: string}}, only known keys; approve needs every
     * required item valid). Returns the normalized checklist.
     *
     * @param  array<mixed>  $checklist
     * @return array<string, array{valid: bool, note?: string}>
     *
     * @throws ValidationException
     */
    protected function validateActionInput(ApprovalWorkflowStep $step, string $action, ?string $reason, array $checklist): array
    {
        $errors = [];
        if ($action !== 'approve' && $step->option("reason_required_on_{$action}", false) && trim((string) $reason) === '') {
            $errors['reason'] = "A reason is required to {$action} this step.";
        }

        $items = [];
        foreach ($step->checklist() as $item) {
            $items[$item['key']] = $item;
        }
        $normalized = [];
        foreach ($checklist as $key => $entry) {
            $key = (string) $key;
            if (! isset($items[$key])) {
                $errors["checklist.{$key}"] = "Unknown checklist item '{$key}'.";

                continue;
            }
            if (is_array($entry) && in_array($entry['valid'] ?? null, [0, 1, '0', '1'], true)) {
                $entry['valid'] = (bool) $entry['valid']; // same values Laravel's `boolean` rule accepts (form posts)
            }
            if (! is_array($entry) || ! array_key_exists('valid', $entry) || ! is_bool($entry['valid'])) {
                $errors["checklist.{$key}.valid"] = "Checklist item '{$key}' needs valid: true or false.";

                continue;
            }
            $note = $entry['note'] ?? null;
            if ($note !== null && (! is_string($note) || mb_strlen($note) > 1000)) {
                $errors["checklist.{$key}.note"] = "The note of checklist item '{$key}' must be text of at most 1000 characters.";

                continue;
            }
            $normalized[$key] = ['valid' => $entry['valid']] + ($note !== null ? ['note' => $note] : []);
        }

        if ($action === 'approve') {
            foreach ($items as $key => $item) {
                if ($item['required'] && ! isset($errors["checklist.{$key}"]) && ! isset($errors["checklist.{$key}.valid"])
                    && ($normalized[$key]['valid'] ?? false) !== true) {
                    $errors["checklist.{$key}"] = "Checklist item '{$item['label']}' must be valid to approve.";
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $normalized;
    }
}
