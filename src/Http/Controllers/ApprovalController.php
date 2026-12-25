<?php

namespace ESolution\ApprovalFlow\Http\Controllers;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Contracts\ProvidesApprovalData;
use ESolution\ApprovalFlow\Services\AuditService;
use ESolution\ApprovalFlow\Services\AuthorizationService;
use ESolution\ApprovalFlow\Services\DelegationService;
use ESolution\ApprovalFlow\Services\InstantApprovalService;
use ESolution\ApprovalFlow\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ApprovalController extends Controller
{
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

        return response()->json(['data' => $result]);
    }

    /**
     * POST /api/approval/submit
     * Start a new approval workflow.
     *
     * The workflow is resolved server-side: with `action`, rules are evaluated
     * against data loaded from the approvable model itself (never the client
     * `data`); otherwise the module default is used. Client-supplied
     * workflow_id / rule_id are ignored so a requester cannot pick a weaker workflow.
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

        $workflowId = $ruleId = null;
        if ($request->filled('action')) {
            [$data, $detailData] = $this->routingData($request->input('approvable_type'), $request->input('approvable_id'), $tenantId);

            $check = $this->workflowEngine->checkApprovalRequired(
                module: $request->input('module'),
                action: $request->input('action'),
                data: $data,
                detailData: $detailData,
                tenantId: $tenantId,
            );
            if ($check['required'] ?? false) {
                $workflowId = $check['workflow_id'];
                $ruleId = $check['rule_id'];
            }
        }

        $instance = $this->workflowEngine->submit(
            module: $request->input('module'),
            approvableType: $request->input('approvable_type'),
            approvableId: $request->input('approvable_id'),
            workflowId: $workflowId,
            ruleId: $ruleId,
            metadata: $request->input('metadata', []),
            tenantId: $tenantId,
        );

        return response()->json(['data' => $instance], 201);
    }

    /**
     * Load the registered, tenant-owned approvable and return [data, detailData] for rule routing.
     *
     * @return array{0: array, 1: array}
     */
    protected function routingData(string $type, string $id, ?string $tenantId): array
    {
        $types = (array) config('approval-flow.approvable_types', []);
        $class = $types[$type] ?? (in_array($type, $types, true) ? $type : Relation::getMorphedModel($type));

        if (! $class || ! is_subclass_of($class, Model::class)) {
            abort(422, 'approvable_type is not registered for rule routing');
        }

        $model = $class::find($id);
        $owner = $model?->getAttributes()['tenant_id'] ?? null;
        if (! $model || ($owner !== null && (string) $owner !== (string) $tenantId)) {
            abort(404, 'Approvable not found');
        }

        return $model instanceof ProvidesApprovalData
            ? [$model->approvalData(), $model->approvalDetailData()]
            : [$model->attributesToArray(), []];
    }

    /**
     * POST /api/approval/{instanceId}/approve
     * Approve a task.
     *
     * Authorization: enforced at service layer (WorkflowEngine::approve).
     */
    public function approve(Request $request, string $instanceId): JsonResponse
    {
        $request->validate([
            'task_id' => 'required|uuid',
            'comment' => 'nullable|string',
        ]);

        $taskId = $request->input('task_id');

        // Validate task belongs to this instance (prevents URL/task mismatch)
        $this->authorizationService->validateTaskBelongsToInstance($taskId, $instanceId);

        $tenantId = $this->identityResolver?->getTenantId();
        $idempotencyKey = $request->header('X-Idempotency-Key');

        // Authorization check happens inside WorkflowEngine::approve
        $task = $this->workflowEngine->approve(
            taskId: $taskId,
            comment: $request->input('comment'),
            idempotencyKey: $idempotencyKey,
            tenantId: $tenantId,
        );

        return response()->json(['data' => $task]);
    }

    /**
     * POST /api/approval/{instanceId}/reject
     * Reject a task.
     *
     * Authorization: enforced at service layer (WorkflowEngine::reject).
     */
    public function reject(Request $request, string $instanceId): JsonResponse
    {
        $request->validate([
            'task_id' => 'required|uuid',
            'comment' => 'nullable|string',
        ]);

        $taskId = $request->input('task_id');

        // Validate task belongs to this instance
        $this->authorizationService->validateTaskBelongsToInstance($taskId, $instanceId);

        $tenantId = $this->identityResolver?->getTenantId();
        $idempotencyKey = $request->header('X-Idempotency-Key');

        // Authorization check happens inside WorkflowEngine::reject
        $task = $this->workflowEngine->reject(
            taskId: $taskId,
            comment: $request->input('comment'),
            idempotencyKey: $idempotencyKey,
            tenantId: $tenantId,
        );

        return response()->json(['data' => $task]);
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

        return response()->json(['data' => $status]);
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

        return response()->json(['data' => $verification]);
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

        return response()->json(['data' => $instance]);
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

        return response()->json(['data' => $tasks]);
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

        return response()->json(['data' => $task]);
    }

    /**
     * POST /api/approval/{instanceId}/instant/challenge
     * Request an instant approval challenge.
     *
     * Authorization: enforced at service layer (InstantApprovalService::requestChallenge).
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

        return response()->json(['data' => $challenge]);
    }

    /**
     * POST /api/approval/{instanceId}/instant/verify
     * Verify instant approval challenge and approve.
     *
     * Authorization: enforced at service layer (InstantApprovalService::instantApprove).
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

        return response()->json(['data' => $instance]);
    }
}
