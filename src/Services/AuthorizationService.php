<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Support\ApproverTenancy;
use Illuminate\Support\Facades\Gate;

/**
 * Domain-level authorization service.
 *
 * Enforces actor entitlement AND tenant isolation at the service layer,
 * so authorization is applied regardless of entry point (controller,
 * command, queue job, etc.).
 *
 * Tenant enforcement rules (applied to every action method):
 * - If the target resource is tenant-scoped, the caller MUST have a matching tenant.
 * - A null-tenant caller CANNOT access tenant-scoped resources.
 * - A null-tenant resource (system-level) is accessible to any authenticated caller.
 *
 * Service-level enforcement can be toggled via config:
 *   'approval-flow.enforce_service_auth' => true|false
 *
 * When disabled (e.g. for system-level jobs, commands, or tests),
 * all authorization methods become no-ops.
 */
class AuthorizationService
{
    public function __construct(
        protected ?IdentityResolver $identityResolver = null,
    ) {}

    /**
     * Verify the current actor is the assigned approver for a task,
     * AND the task's instance belongs to the caller's tenant.
     *
     * @throws UnauthorizedActionException
     */
    public function authorizeTaskAction(string $taskId): void
    {
        if (! $this->isEnforcementEnabled()) {
            return;
        }

        $actor = $this->resolveActor();
        $task = ApprovalTask::with('instance')->where('id', $taskId)->first();

        if (! $task) {
            throw new UnauthorizedActionException("Task {$taskId} not found.");
        }

        // Tenant boundary enforcement
        $this->enforceTenantBoundary($task->instance?->tenant_id);

        if ($task->instance && $this->isSelfApproval($task->instance, $actor['type'], $actor['id'])) {
            throw new UnauthorizedActionException('You cannot act on your own approval request.');
        }

        // Actor assignment check
        if ($task->assignee_type !== $actor['type'] || $task->assignee_id !== $actor['id']) {
            throw new UnauthorizedActionException('You are not authorized to act on this task.');
        }

        // 2.1 per-step permission, on top of the assignment
        $step = ApprovalWorkflowStep::find($task->step_id);
        if ($step && ! $this->hasStepPermission($step)) {
            throw new UnauthorizedActionException('You do not have the permission required for this approval step.');
        }
    }

    /**
     * True when the step has no `permission` option or the current user holds it (Gate). A malformed
     * (non 3-segment) permission never passes.
     */
    public function hasStepPermission(ApprovalWorkflowStep $step): bool
    {
        $permission = $step->permission();
        if ($permission === null) {
            return true;
        }

        return (bool) preg_match(ApprovalFlow::PERMISSION_PATTERN, $permission) && Gate::allows($permission);
    }

    /**
     * 2.1: only the requester resubmits a returned request (tenant boundary applies).
     *
     * @throws UnauthorizedActionException
     */
    public function authorizeResubmit(string $instanceId): void
    {
        if (! $this->isEnforcementEnabled()) {
            return;
        }

        $instance = ApprovalInstance::where('id', $instanceId)->first();
        if (! $instance) {
            throw new UnauthorizedActionException("Instance {$instanceId} not found.");
        }
        $this->enforceTenantBoundary($instance->tenant_id);

        $actor = $this->resolveActor();
        if ($instance->submitted_by_type !== $actor['type'] || (string) $instance->submitted_by_id !== $actor['id']) {
            throw new UnauthorizedActionException('Only the requester can resubmit this request.');
        }
    }

    /**
     * Verify the current actor may instant-approve the whole instance:
     * tenant match, not the requester, and either the instant-approve
     * permission or approver authority on EVERY remaining step (sole
     * approver for "all" steps).
     *
     * @throws UnauthorizedActionException
     */
    public function authorizeInstantApproval(string $instanceId): void
    {
        if (! $this->isEnforcementEnabled()) {
            return;
        }

        $instance = ApprovalInstance::with('currentStep')->where('id', $instanceId)->first();
        if (! $instance) {
            throw new UnauthorizedActionException("Instance {$instanceId} not found.");
        }
        $this->enforceTenantBoundary($instance->tenant_id);

        $actor = $this->resolveActor();
        if ($this->isSelfApproval($instance, $actor['type'], $actor['id'])) {
            throw new UnauthorizedActionException('You cannot approve your own approval request.');
        }

        if (Gate::allows((string) config('approval-flow.permissions.instant_approve', 'Approval.Requests.InstantApprove'))) {
            return;
        }

        $current = $instance->currentStep;
        if (! $current) {
            throw new UnauthorizedActionException('You are not an authorized approver for this instance.');
        }

        $currentApprovers = ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $current->id)
            ->where('state', 'pending')
            ->get(['assignee_type', 'assignee_id'])
            ->map(fn ($t) => ['type' => $t->assignee_type, 'id' => $t->assignee_id])
            ->all();

        $steps = [[$current, $currentApprovers]];
        $resolvers = config('approval-flow.approver_resolvers', []);
        $later = ApprovalWorkflowStep::where('workflow_id', $instance->workflow_id)
            ->where('order', '>', $current->order)
            ->orderBy('order')
            ->get();
        foreach ($later as $step) {
            $resolverClass = $resolvers[$step->resolver_key] ?? null;
            $resolver = $resolverClass ? app($resolverClass) : null;
            $approvers = match (true) {
                $resolver instanceof ContextAwareApproverResolver => $resolver->resolveWithContext($step->resolver_params ?? [], ApprovalContext::for($instance, $step)),
                $resolver !== null => $resolver->resolve($step->resolver_params ?? [], $instance->tenant_id),
                default => [],
            };
            $steps[] = [$step, ApproverTenancy::filter($approvers, $instance->tenant_id)];
        }

        foreach ($steps as [$step, $approvers]) {
            $isActor = fn ($a) => $a['type'] === $actor['type'] && (string) $a['id'] === $actor['id'];
            $mine = array_filter($approvers, $isActor);
            $others = array_filter($approvers, fn ($a) => ! $isActor($a));

            if (! $mine || ($step->approval_type === 'all' && $others) || ! $this->hasStepPermission($step)) {
                throw new UnauthorizedActionException('Instant approval requires approver authority on every remaining step.');
            }
        }
    }

    /**
     * True when self-approval is disallowed and the actor is the requester.
     */
    public function isSelfApproval(ApprovalInstance $instance, string $actorType, string $actorId): bool
    {
        if (! $this->isEnforcementEnabled() || config('approval-flow.allow_self_approval', false)) {
            return false;
        }

        return $instance->submitted_by_type === $actorType && (string) $instance->submitted_by_id === $actorId;
    }

    /**
     * Verify the current actor has a pending task on the given instance,
     * AND the instance belongs to the caller's tenant.
     *
     * Used for instance-level actions like instant approval.
     *
     * @throws UnauthorizedActionException
     */
    public function authorizeInstanceApprover(string $instanceId): void
    {
        if (! $this->isEnforcementEnabled()) {
            return;
        }

        // Tenant boundary enforcement
        $instance = ApprovalInstance::where('id', $instanceId)->first();
        if (! $instance) {
            throw new UnauthorizedActionException("Instance {$instanceId} not found.");
        }
        $this->enforceTenantBoundary($instance->tenant_id);

        // Actor check
        $actor = $this->resolveActor();

        $hasPendingTask = ApprovalTask::where('instance_id', $instanceId)
            ->where('assignee_type', $actor['type'])
            ->where('assignee_id', $actor['id'])
            ->where('state', 'pending')
            ->exists();

        if (! $hasPendingTask) {
            throw new UnauthorizedActionException('You are not an authorized approver for this instance.');
        }
    }

    /**
     * Verify the current actor is allowed to cancel an instance,
     * AND the instance belongs to the caller's tenant.
     *
     * Authorization rules:
     * 1. Tenant boundary must match
     * 2. The submitter (actor who created the instance) can cancel
     * 3. An assigned approver on the instance can cancel
     *
     * @throws UnauthorizedActionException
     */
    public function authorizeCancelAction(string $instanceId): void
    {
        if (! $this->isEnforcementEnabled()) {
            return;
        }

        $actor = $this->resolveActor();

        $instance = ApprovalInstance::where('id', $instanceId)->first();

        if (! $instance) {
            throw new UnauthorizedActionException("Instance {$instanceId} not found.");
        }

        // Tenant boundary enforcement
        $this->enforceTenantBoundary($instance->tenant_id);

        // Check 1: Is the actor the original submitter?
        if ($instance->submitted_by_type === $actor['type'] && $instance->submitted_by_id === $actor['id']) {
            return;
        }

        // Check 2: Does the actor have a pending task on this instance?
        $hasPendingTask = ApprovalTask::where('instance_id', $instanceId)
            ->where('assignee_type', $actor['type'])
            ->where('assignee_id', $actor['id'])
            ->where('state', 'pending')
            ->exists();

        if ($hasPendingTask) {
            return;
        }

        throw new UnauthorizedActionException('You are not authorized to cancel this instance.');
    }

    /**
     * Verify the current actor has access to an instance (for reads).
     *
     * Two access levels (configured via 'approval-flow.read_access_level'):
     *
     * 'tenant' — tenant-scoped reads (broader access):
     *   - Tenant-scoped instance → caller MUST be in the same tenant
     *   - System-level instance (null tenant) → any authenticated caller can read
     *   - Null-tenant caller → CANNOT read tenant-scoped instances
     *
     * 'actor' (default) — enterprise least-privilege reads:
     *   - All tenant rules above PLUS
     *   - Caller must be the instance submitter, OR
     *   - Caller must have/had a task on this instance (any state), OR
     *   - Caller's actor type is listed in 'read_access_admin_types' config
     *
     * @throws UnauthorizedActionException
     */
    public function authorizeInstanceRead(string $instanceId): void
    {
        if (! $this->isEnforcementEnabled()) {
            return;
        }

        $instance = ApprovalInstance::where('id', $instanceId)->first();

        if (! $instance) {
            throw new UnauthorizedActionException("Instance {$instanceId} not found.");
        }

        // Tenant boundary enforcement (always applied)
        $this->enforceTenantBoundary($instance->tenant_id);

        // Actor-level entitlement check (only when configured)
        $accessLevel = config('approval-flow.read_access_level', 'actor');

        if ($accessLevel === 'actor') {
            $this->enforceActorParticipation($instance);
        }
    }

    /**
     * Validate that a task belongs to the specified instance.
     *
     * This is always enforced (not subject to enforcement toggle)
     * as it's a structural validation, not an authorization check.
     *
     * @throws UnauthorizedActionException
     */
    public function validateTaskBelongsToInstance(string $taskId, string $instanceId): void
    {
        $task = ApprovalTask::select('instance_id')->where('id', $taskId)->first();

        if (! $task || $task->instance_id !== $instanceId) {
            throw new UnauthorizedActionException('Task does not belong to this approval instance.', 422);
        }
    }

    // ──────────────────────────────────────────────────────
    // Internal helpers
    // ──────────────────────────────────────────────────────

    /**
     * Enforce actor participation: the caller must be the instance submitter,
     * have a task on this instance, or belong to an admin actor type.
     *
     * @throws UnauthorizedActionException
     */
    protected function enforceActorParticipation(ApprovalInstance $instance): void
    {
        $actor = $this->resolveActor();

        // Check 1: Is the actor the original submitter?
        if ($instance->submitted_by_type === $actor['type'] && $instance->submitted_by_id === $actor['id']) {
            return;
        }

        // Check 2: Does the actor have any task (pending, approved, rejected, etc.) on this instance?
        $hasTask = ApprovalTask::where('instance_id', $instance->id)
            ->where('assignee_type', $actor['type'])
            ->where('assignee_id', $actor['id'])
            ->exists();

        if ($hasTask) {
            return;
        }

        // Check 3: Is the actor's type listed as an admin type? (e.g. 'admin', 'superadmin')
        $adminTypes = (array) config('approval-flow.read_access_admin_types', []);

        if (in_array($actor['type'], $adminTypes, true)) {
            return;
        }

        throw new UnauthorizedActionException('You are not authorized to read this approval instance.');
    }

    /**
     * Enforce tenant boundary: if the resource is tenant-scoped, the caller
     * must have a matching tenant. A null-tenant caller cannot access
     * tenant-scoped resources.
     *
     * Rules:
     * - Resource tenant null → accessible to any authenticated caller (system-level)
     * - Resource tenant set, caller tenant null → DENIED (no cross-tenant access)
     * - Resource tenant set, caller tenant set, mismatch → DENIED
     * - Resource tenant set, caller tenant set, match → OK
     *
     * @throws UnauthorizedActionException
     */
    protected function enforceTenantBoundary(?string $resourceTenantId): void
    {
        // System-level resources (no tenant) are accessible to everyone
        if ($resourceTenantId === null) {
            return;
        }

        $callerTenantId = $this->identityResolver?->getTenantId();

        // Null-tenant caller cannot access tenant-scoped resources
        if ($callerTenantId === null) {
            throw new UnauthorizedActionException('Tenant context is required to access this resource.');
        }

        // Tenant mismatch
        if ($callerTenantId !== $resourceTenantId) {
            throw new UnauthorizedActionException('You do not have access to this resource.');
        }
    }

    /**
     * Check if service-level authorization enforcement is enabled.
     *
     * Enforcement is enabled by default. Disable for:
     * - System-level commands/jobs (no user context)
     * - Tests that exercise service logic without identity setup
     * - Internal cross-service calls with pre-verified context
     */
    protected function isEnforcementEnabled(): bool
    {
        return (bool) config('approval-flow.enforce_service_auth', true);
    }

    /**
     * Resolve the current actor from the IdentityResolver.
     *
     * @return array{type: string, id: string}
     */
    protected function resolveActor(): array
    {
        return [
            'type' => $this->identityResolver?->getActorType() ?? 'system',
            'id' => $this->identityResolver?->getActorId() ?? 'system',
        ];
    }
}
