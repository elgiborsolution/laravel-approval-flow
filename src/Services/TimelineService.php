<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalLog;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Support\ApprovableTypes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 2.1 approval timeline of one subject (latest instance): steps, approvers, actions taken and what
 * the caller may do. A fixed number of queries (subject, instance, workflow, steps, tasks, logs, resubmit count),
 * whatever the number of steps or actions.
 */
class TimelineService
{
    public function __construct(
        protected AuthorizationService $authorizationService,
        protected ?IdentityResolver $identityResolver = null,
    ) {}

    /**
     * @return array{
     *     subject: array{type: string, id: string},
     *     instance: array{id: string, state: 'pending'|'approved'|'rejected'|'returned'|'cancelled'|'expired', current_step_id: string|null, resubmit_count: int, max_resubmits: int, submitted_by: array{type: string|null, id: string|null, name: string|null}, created_at: string|null, updated_at: string|null},
     *     current_step: array{id: string, key: string, order: int, name: string}|null,
     *     steps: list<array{id: string, key: string, order: int, name: string, approval_type: 'any'|'all', status: 'waiting'|'current'|'approved'|'rejected'|'returned', permission: string|null, allow_return: bool, reason_required: array{reject: bool, return: bool}, checklist: list<array{key: string, label: string, required: bool}>, approvers: list<array{type: string, id: string, name: string|null, state: string, acted_at: string|null}>}>,
     *     actions: list<array{seq: int|null, action: string, step_id: string|null, step_key: string|null, task_id: string|null, actor: array{type: string, id: string, name: string|null}, reason: string|null, checklist: array<string, array{valid: bool, note?: string}>|null, created_at: string}>,
     *     allowed_actions: list<'approve'|'reject'|'return'|'resubmit'|'cancel'>,
     *     task_id: string|null
     * }
     *
     * @throws NotFoundHttpException unknown type, subject not in the caller's tenant, or no approval yet (404)
     * @throws UnauthorizedActionException caller is neither requester, approver nor holder of the view permission (403)
     */
    public function forSubject(string $type, string $id): array
    {
        $tenantId = $this->identityResolver?->getTenantId();
        $subject = ApprovableTypes::resolve($type) ? ApprovableTypes::find($type, $id, $tenantId) : null;
        $instance = $subject === null ? null : ApprovalInstance::query()
            ->where('approvable_type', $subject->getMorphClass())
            ->where('approvable_id', (string) $subject->getKey())
            ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId))
            ->orderByRaw("case when state in ('pending', 'returned') then 0 else 1 end") // the open request, if any
            ->orderByDesc('created_at')
            ->orderByDesc('id') // time-ordered ids (HasUuids) break same-second ties
            ->first();
        if ($instance === null) {
            throw new NotFoundHttpException('Approval not found.');
        }

        $workflow = $instance->workflow()->firstOrFail();
        $steps = ApprovalWorkflowStep::where('workflow_id', $instance->workflow_id)->orderBy('order')->get();
        $steps->each->setRelation('workflow', $workflow);
        $tasks = ApprovalTask::where('instance_id', $instance->id)->orderBy('created_at')->get();
        $logs = ApprovalLog::where('instance_id', $instance->id)->orderBy('seq')->orderBy('created_at')->get();

        $actor = [
            'type' => $this->identityResolver?->getActorType() ?? 'system',
            'id' => $this->identityResolver?->getActorId() ?? 'system',
        ];
        $this->authorizeRead($instance, $tasks, $actor);

        $stepsById = $steps->keyBy('id');
        $taskStep = $tasks->pluck('step_id', 'id');
        $current = $instance->current_step_id ? $stepsById->get($instance->current_step_id) : null;

        $names = ApprovalFlow::actorNames(array_values(array_unique(array_merge(
            $instance->submitted_by_type === 'user' ? [(string) $instance->submitted_by_id] : [],
            $tasks->where('assignee_type', 'user')->pluck('assignee_id')->map(fn ($v) => (string) $v)->all(),
            $logs->where('actor_type', 'user')->pluck('actor_id')->map(fn ($v) => (string) $v)->all(),
        ))));
        $ref = fn (?string $type, ?string $id) => ['type' => $type, 'id' => $id, 'name' => $type === 'user' && $id !== null ? ($names[$id] ?? null) : null];

        // Step status from the last action taken on it; the current step overrides.
        $lastAction = [];
        $actions = [];
        foreach ($logs as $log) {
            $stepId = $log->task_id ? ($taskStep[$log->task_id] ?? null) : ($log->metadata['step_id'] ?? null);
            if ($stepId && in_array($log->action, ['approved', 'rejected', 'returned'], true)) {
                $lastAction[$stepId] = $log->action;
            }
            $actions[] = [
                'seq' => $log->seq,
                'action' => $log->action,
                'step_id' => $stepId,
                'step_key' => $stepId ? $stepsById->get($stepId)?->key() : null,
                'task_id' => $log->task_id,
                'actor' => $ref($log->actor_type, (string) $log->actor_id),
                'reason' => $log->comment,
                'checklist' => $log->metadata['checklist'] ?? null,
                'created_at' => $log->created_at->toIso8601String(),
            ];
        }

        $stepRows = $steps->map(function (ApprovalWorkflowStep $step) use ($instance, $current, $lastAction, $tasks, $ref) {
            $status = match (true) {
                $current?->id === $step->id && $instance->state === 'pending' => 'current',
                $current?->id === $step->id && $instance->state === 'returned' => 'returned',
                isset($lastAction[$step->id]) => $lastAction[$step->id],
                $instance->state === 'approved' => 'approved', // instant approval
                default => 'waiting',
            };
            // Latest task per approver (earlier rounds are expired copies).
            $approvers = $tasks->where('step_id', $step->id)->sortBy(fn (ApprovalTask $t) => $t->state === 'pending')->keyBy(fn ($t) => $t->assignee_type.':'.$t->assignee_id)
                ->map(fn (ApprovalTask $t) => $ref($t->assignee_type, (string) $t->assignee_id) + ['state' => $t->state, 'acted_at' => $t->acted_at?->toIso8601String()])
                ->values()->all();

            return [
                'id' => $step->id,
                'key' => $step->key(),
                'order' => $step->order,
                'name' => (string) ($step->options['label'] ?? $step->name),
                'approval_type' => $step->approval_type,
                'status' => $status,
                'permission' => $step->permission(),
                'allow_return' => (bool) $step->option('allow_return', false),
                'reason_required' => [
                    'reject' => (bool) $step->option('reason_required_on_reject', false),
                    'return' => (bool) $step->option('reason_required_on_return', false),
                ],
                'checklist' => $step->checklist(),
                'approvers' => $approvers,
            ];
        })->all();

        $resubmits = WorkflowEngine::resubmitCount($instance); // in the record's current approval cycle
        $maxResubmits = WorkflowEngine::maxResubmits($current ?? $steps->first() ?? new ApprovalWorkflowStep);
        [$allowed, $taskId] = $this->allowedActions($instance, $current, $tasks, $actor, $resubmits, $maxResubmits);

        return [
            'subject' => ['type' => $type, 'id' => (string) $subject->getKey()],
            'instance' => [
                'id' => $instance->id,
                'state' => $instance->state,
                'current_step_id' => $instance->current_step_id,
                'resubmit_count' => $resubmits,
                'max_resubmits' => $maxResubmits,
                'submitted_by' => $ref($instance->submitted_by_type, $instance->submitted_by_id === null ? null : (string) $instance->submitted_by_id),
                'created_at' => $instance->created_at?->toIso8601String(),
                'updated_at' => $instance->updated_at?->toIso8601String(),
            ],
            'current_step' => $current ? ['id' => $current->id, 'key' => $current->key(), 'order' => $current->order, 'name' => (string) ($current->options['label'] ?? $current->name)] : null,
            'steps' => $stepRows,
            'actions' => $actions,
            'allowed_actions' => $allowed,
            'task_id' => $taskId,
        ];
    }

    /**
     * Requester, anyone with a task on the instance, read_access_admin_types, the view permission
     * (permissions.requests_view), or anyone of the tenant when read_access_level is `tenant`.
     *
     * @param  iterable<ApprovalTask>  $tasks
     * @param  array{type: string, id: string}  $actor
     */
    protected function authorizeRead(ApprovalInstance $instance, iterable $tasks, array $actor): void
    {
        if ($this->isRequester($instance, $actor) || config('approval-flow.read_access_level', 'actor') === 'tenant'
            || in_array($actor['type'], (array) config('approval-flow.read_access_admin_types', []), true)) {
            return;
        }
        foreach ($tasks as $task) {
            if ($task->assignee_type === $actor['type'] && (string) $task->assignee_id === $actor['id']) {
                return;
            }
        }
        $permission = config('approval-flow.permissions.requests_view');
        if (is_string($permission) && $permission !== '' && Gate::allows($permission)) {
            return;
        }

        throw new UnauthorizedActionException('You are not authorized to view this approval.');
    }

    /**
     * @param  Collection<int, ApprovalTask>  $tasks
     * @param  array{type: string, id: string}  $actor
     * @return array{0: list<string>, 1: ?string}
     */
    protected function allowedActions(ApprovalInstance $instance, ?ApprovalWorkflowStep $current, $tasks, array $actor, int $resubmits, int $maxResubmits): array
    {
        $allowed = [];
        $mine = $tasks->first(fn (ApprovalTask $t) => $t->state === 'pending' && $t->assignee_type === $actor['type'] && (string) $t->assignee_id === $actor['id']);
        $taskId = null;

        if ($instance->state === 'pending' && $current && $mine && $mine->step_id === $current->id
            && ! $this->authorizationService->isSelfApproval($instance, $actor['type'], $actor['id'])
            && $this->authorizationService->hasStepPermission($current)) {
            $allowed = ['approve', 'reject'];
            if ($current->option('allow_return', false)) {
                $allowed[] = 'return';
            }
            $taskId = $mine->id;
        }
        if ($instance->state === 'returned' && $this->isRequester($instance, $actor) && $resubmits < $maxResubmits) {
            $allowed[] = 'resubmit';
        }
        if (in_array($instance->state, ['pending', 'returned'], true) && ($this->isRequester($instance, $actor) || $mine)) {
            $allowed[] = 'cancel';
        }

        return [$allowed, $taskId];
    }

    /** @param  array{type: string, id: string}  $actor */
    protected function isRequester(ApprovalInstance $instance, array $actor): bool
    {
        return $instance->submitted_by_type === $actor['type'] && (string) $instance->submitted_by_id === $actor['id'];
    }
}
