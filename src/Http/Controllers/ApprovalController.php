<?php

namespace ESolution\ApprovalFlow\Http\Controllers;

use Dedoc\Scramble\Attributes\HeaderParameter;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Contracts\ProvidesApprovalData;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Services\AuditService;
use ESolution\ApprovalFlow\Services\AuthorizationService;
use ESolution\ApprovalFlow\Services\DelegationService;
use ESolution\ApprovalFlow\Services\InstantApprovalService;
use ESolution\ApprovalFlow\Services\TimelineService;
use ESolution\ApprovalFlow\Services\WorkflowEngine;
use ESolution\ApprovalFlow\Support\ApprovableTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ApprovalController extends Controller
{
    /** Body of approve / reject / return. `reason` is the 2.1 name of `comment` (reason wins). */
    private const ACTION_RULES = [
        'task_id' => 'required|uuid',
        'comment' => 'nullable|string',
        'reason' => 'nullable|string|max:5000',
        'checklist' => 'nullable|array', // items checked against the step in WorkflowEngine (422 per item)
    ];

    public function __construct(
        protected WorkflowEngine $workflowEngine,
        protected AuditService $auditService,
        protected DelegationService $delegationService,
        protected InstantApprovalService $instantApprovalService,
        protected AuthorizationService $authorizationService,
        protected ?IdentityResolver $identityResolver = null,
    ) {}

    /**
     * POST /api/approval/check
     * Check if an action requires approval.
     */
    public function check(Request $request): JsonResponse
    {
        $request->validate([
            'module' => 'required|string',
            'action' => 'required|string',
            'data' => 'nullable|array',
            'detail_data' => 'nullable|array',
        ]);

        $tenantId = $this->identityResolver?->getTenantId();

        $result = $this->workflowEngine->checkApprovalRequired(
            module: $request->input('module'),
            action: $request->input('action'),
            data: $request->input('data', []),
            detailData: $request->input('detail_data', []),
            tenantId: $tenantId,
        );

        return ApiResponse::enabled() ? ApiResponse::success($result) : response()->json(['data' => $result]);
    }

    /**
     * POST /api/approval/submit
     * Start a new approval workflow.
     *
     * The approvable must be a registered type (approvable_types / morph map)
     * owned by the caller's tenant. The workflow is resolved server-side: rules
     * are evaluated against data loaded from that model (never client `data`);
     * `action` is required when the module has rules. Client-supplied
     * workflow_id / rule_id are ignored.
     */
    public function submit(Request $request): JsonResponse
    {
        $request->validate([
            'module' => 'required|string',
            'approvable_type' => 'required|string',
            'approvable_id' => 'required|string',
            'action' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        $tenantId = $this->identityResolver?->getTenantId();
        $module = $request->input('module');

        if (! ApprovableTypes::resolve($request->input('approvable_type'))) {
            abort(422, 'approvable_type is not registered');
        }
        $model = ApprovableTypes::find($request->input('approvable_type'), $request->input('approvable_id'), $tenantId);
        if (! $model) {
            abort(404, 'Approvable not found');
        }

        $workflowId = $ruleId = null;
        if ($request->filled('action')) {
            [$data, $detailData] = $model instanceof ProvidesApprovalData
                ? [$model->approvalData(), $model->approvalDetailData()]
                : [$model->attributesToArray(), []];

            $check = $this->workflowEngine->checkApprovalRequired(
                module: $module,
                action: $request->input('action'),
                data: $data,
                detailData: $detailData,
                tenantId: $tenantId,
            );
            if ($check['required'] ?? false) {
                $workflowId = $check['workflow_id'];
                $ruleId = $check['rule_id'];
            }
        } elseif (ApprovalRule::active()->where('module', $module)
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id'))->exists()) {
            // Without an action the rules could not be evaluated and the default could be weaker.
            abort(422, 'action is required for modules with approval rules');
        }

        $instance = $this->workflowEngine->submit(
            module: $module,
            approvableType: $model->getMorphClass(),
            approvableId: (string) $model->getKey(),
            workflowId: $workflowId,
            ruleId: $ruleId,
            metadata: $request->input('metadata', []),
            tenantId: $tenantId,
        );

        return ApiResponse::enabled() ? ApiResponse::created($instance) : response()->json(['data' => $instance], 201);
    }

    /**
     * POST /api/approval/{instanceId}/approve
     * Approve a task.
     *
     * Authorization: enforced at service layer (WorkflowEngine::approve).
     */
    #[HeaderParameter('X-Idempotency-Key', 'Optional. A retry with the same key within 24h returns the original result instead of acting twice.')]
    public function approve(Request $request, string $instanceId): JsonResponse
    {
        $request->validate(self::ACTION_RULES);

        $taskId = $request->input('task_id');

        // Validate task belongs to this instance (prevents URL/task mismatch)
        $this->authorizationService->validateTaskBelongsToInstance($taskId, $instanceId);

        $tenantId = $this->identityResolver?->getTenantId();
        $idempotencyKey = $request->header('X-Idempotency-Key');

        // Authorization check happens inside WorkflowEngine::approve
        $task = $this->workflowEngine->approve(
            taskId: $taskId,
            comment: $this->reason($request),
            idempotencyKey: $idempotencyKey,
            tenantId: $tenantId,
            checklist: $request->input('checklist', []),
        );

        return ApiResponse::enabled() ? ApiResponse::success($task) : response()->json(['data' => $task]);
    }

    /**
     * POST /api/approval/{instanceId}/reject
     * Reject a task.
     *
     * Authorization: enforced at service layer (WorkflowEngine::reject).
     */
    #[HeaderParameter('X-Idempotency-Key', 'Optional. A retry with the same key within 24h returns the original result instead of acting twice.')]
    public function reject(Request $request, string $instanceId): JsonResponse
    {
        $request->validate(self::ACTION_RULES);

        $taskId = $request->input('task_id');

        // Validate task belongs to this instance
        $this->authorizationService->validateTaskBelongsToInstance($taskId, $instanceId);

        $tenantId = $this->identityResolver?->getTenantId();
        $idempotencyKey = $request->header('X-Idempotency-Key');

        // Authorization check happens inside WorkflowEngine::reject
        $task = $this->workflowEngine->reject(
            taskId: $taskId,
            comment: $this->reason($request),
            idempotencyKey: $idempotencyKey,
            tenantId: $tenantId,
            checklist: $request->input('checklist', []),
        );

        return ApiResponse::enabled() ? ApiResponse::success($task) : response()->json(['data' => $task]);
    }

    /**
     * POST /api/approval/{instanceId}/return
     * Return the request to the requester for revision (2.1, steps with `allow_return`).
     *
     * Authorization: assigned approver holding the step permission (service layer). Another tenant's
     * instance answers 404.
     */
    #[HeaderParameter('X-Idempotency-Key', 'Optional. A retry with the same key within 24h returns the original result instead of acting twice.')]
    public function returnForRevision(Request $request, string $instanceId): JsonResponse
    {
        $request->validate(self::ACTION_RULES);
        $this->findInstanceForCaller($instanceId);
        $this->authorizationService->validateTaskBelongsToInstance($request->input('task_id'), $instanceId);

        $task = $this->workflowEngine->returnForRevision(
            taskId: $request->input('task_id'),
            reason: $this->reason($request),
            checklist: $request->input('checklist', []),
            idempotencyKey: $request->header('X-Idempotency-Key'),
            tenantId: $this->identityResolver?->getTenantId(),
        );
        $instance = ApprovalInstance::findOrFail($instanceId);
        $body = ['task' => $task, 'state' => $instance->state];

        return ApiResponse::enabled() ? ApiResponse::success($body) : response()->json(['data' => $body]);
    }

    /**
     * POST /api/approval/{instanceId}/resubmit
     * The requester resubmits a returned request (2.1).
     *
     * Authorization: the requester only. Another tenant's instance answers 404.
     */
    public function resubmit(Request $request, string $instanceId): JsonResponse
    {
        $request->validate(['comment' => 'nullable|string|max:5000']);
        $this->findInstanceForCaller($instanceId);

        $instance = $this->workflowEngine->resubmit(
            instanceId: $instanceId,
            comment: $request->input('comment'),
            tenantId: $this->identityResolver?->getTenantId(),
        );

        return ApiResponse::enabled() ? ApiResponse::success($instance) : response()->json(['data' => $instance]);
    }

    /**
     * GET /api/approval/subjects/{type}/{id}
     * Approval timeline of a record (2.1): latest instance, steps, approvers, actions taken and the
     * actions the caller may take (`allowed_actions`, with the caller's `task_id`).
     *
     * `type` is a registered approvable alias (approvable_types). Authorization: requester, approvers,
     * or `Approval.Requests.View` (permissions.requests_view). Unknown type, another tenant's record or
     * no approval yet: 404.
     */
    public function timeline(TimelineService $timeline, string $type, string $id): JsonResponse
    {
        $data = $timeline->forSubject($type, $id);

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json(['data' => $data]);
    }

    /**
     * GET /api/approval/{instanceId}/status
     * Get approval status.
     *
     * Authorization: enforced at service layer (WorkflowEngine::getStatus).
     */
    public function status(string $instanceId): JsonResponse
    {
        // Authorization + tenant scoping happens inside WorkflowEngine::getStatus
        $status = $this->workflowEngine->getStatus($instanceId);

        return ApiResponse::enabled() ? ApiResponse::success($status) : response()->json(['data' => $status]);
    }

    /**
     * GET /api/approval/{instanceId}/history
     * Get audit trail.
     *
     * Authorization: tenant-scoped read access enforced before returning data.
     */
    public function history(string $instanceId): JsonResponse
    {
        // Authorize read access (tenant + entitlement check)
        $this->authorizationService->authorizeInstanceRead($instanceId);

        $verification = $this->auditService->verifyChain($instanceId);

        return ApiResponse::enabled() ? ApiResponse::success($verification) : response()->json(['data' => $verification]);
    }

    /**
     * POST /api/approval/{instanceId}/cancel
     * Cancel an approval.
     *
     * Authorization: enforced at service layer (WorkflowEngine::cancel).
     * Only submitter or assigned approver can cancel.
     */
    public function cancel(Request $request, string $instanceId): JsonResponse
    {
        $request->validate(['comment' => 'nullable|string']);

        // Authorization check happens inside WorkflowEngine::cancel
        $instance = $this->workflowEngine->cancel(
            instanceId: $instanceId,
            comment: $request->input('comment'),
        );

        return ApiResponse::enabled() ? ApiResponse::success($instance) : response()->json(['data' => $instance]);
    }

    /**
     * GET /api/approval/pending
     * Get pending tasks for current user.
     */
    public function pending(): JsonResponse
    {
        $actorType = $this->identityResolver?->getActorType() ?? 'user';
        $actorId = $this->identityResolver?->getActorId() ?? 'system';
        $tenantId = $this->identityResolver?->getTenantId();

        $tasks = $this->workflowEngine->getPendingTasks($actorType, $actorId, $tenantId);

        return ApiResponse::enabled() ? ApiResponse::success($tasks) : response()->json(['data' => $tasks]);
    }

    /**
     * POST /api/approval/{instanceId}/delegate
     * Delegate a task.
     *
     * Authorization: enforced at service layer (DelegationService::delegateTask).
     */
    public function delegate(Request $request, string $instanceId): JsonResponse
    {
        $request->validate([
            'task_id' => 'required|uuid',
            'delegate_type' => 'required|string',
            'delegate_id' => 'required|string',
            'comment' => 'nullable|string',
        ]);

        $taskId = $request->input('task_id');

        // Validate task belongs to this instance
        $this->authorizationService->validateTaskBelongsToInstance($taskId, $instanceId);

        // Authorization check happens inside DelegationService::delegateTask
        $task = $this->delegationService->delegateTask(
            taskId: $taskId,
            delegateType: $request->input('delegate_type'),
            delegateId: $request->input('delegate_id'),
            comment: $request->input('comment'),
        );

        return ApiResponse::enabled() ? ApiResponse::success($task) : response()->json(['data' => $task]);
    }

    /**
     * POST /api/approval/{instanceId}/instant/challenge
     * Request an instant approval challenge.
     *
     * Authorization: enforced at service layer (InstantApprovalService::requestChallenge).
     * Requires `Approval.Requests.InstantApprove` (approval-flow.permissions.instant_approve),
     * or being an approver on every remaining step.
     */
    public function instantChallenge(Request $request, string $instanceId): JsonResponse
    {
        $actorType = $this->identityResolver?->getActorType() ?? 'user';
        $actorId = $this->identityResolver?->getActorId() ?? 'system';

        // Authorization check happens inside InstantApprovalService::requestChallenge
        $challenge = $this->instantApprovalService->requestChallenge(
            instanceId: $instanceId,
            actorType: $actorType,
            actorId: $actorId,
        );

        return ApiResponse::enabled() ? ApiResponse::success($challenge) : response()->json(['data' => $challenge]);
    }

    /**
     * POST /api/approval/{instanceId}/instant/verify
     * Verify instant approval challenge and approve.
     *
     * Authorization: enforced at service layer (InstantApprovalService::instantApprove).
     * Requires `Approval.Requests.InstantApprove` (approval-flow.permissions.instant_approve),
     * or being an approver on every remaining step.
     */
    public function instantVerify(Request $request, string $instanceId): JsonResponse
    {
        $request->validate([
            'challenge_id' => 'required|uuid',
            'response' => 'required|string',
            'comment' => 'nullable|string',
        ]);

        $tenantId = $this->identityResolver?->getTenantId();

        // Authorization check happens inside InstantApprovalService::instantApprove
        $instance = $this->instantApprovalService->instantApprove(
            instanceId: $instanceId,
            challengeId: $request->input('challenge_id'),
            challengeResponse: $request->input('response'),
            comment: $request->input('comment'),
            tenantId: $tenantId,
        );

        return ApiResponse::enabled() ? ApiResponse::success($instance) : response()->json(['data' => $instance]);
    }

    protected function reason(Request $request): ?string
    {
        return $request->filled('reason') ? $request->input('reason') : $request->input('comment');
    }

    /** 2.1 endpoints answer 404 for another tenant's (or a missing) instance. */
    protected function findInstanceForCaller(string $instanceId): ApprovalInstance
    {
        $tenantId = $this->identityResolver?->getTenantId();

        return ApprovalInstance::where('id', $instanceId)
            ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId))
            ->first() ?? throw new NotFoundHttpException('Approval not found.');
    }
}
