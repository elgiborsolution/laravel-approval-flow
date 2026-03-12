<?php

namespace ESolution\ApprovalFlow\Http\Controllers;

use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Services\AuditService;
use ESolution\ApprovalFlow\Services\ConfigResolver;
use ESolution\ApprovalFlow\Services\MetricsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ApprovalAdminController extends Controller
{
    public function __construct(
        protected ConfigResolver $configResolver,
        protected AuditService $auditService,
        protected MetricsService $metricsService,
    ) {}

    /**
     * GET /api/approval-admin/settings
     */
    public function listSettings(Request $request): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        return response()->json([
            'data' => [
                'mode' => $this->configResolver->resolveMode($tenantId),
            ],
        ]);
    }

    /**
     * PUT /api/approval-admin/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $request->validate([
            'key' => 'required|string',
            'value' => 'required|string',
            'module' => 'nullable|string',
        ]);

        $tenantId = $request->header('X-Tenant');

        $this->configResolver->set(
            key: $request->input('key'),
            value: $request->input('value'),
            tenantId: $tenantId,
            module: $request->input('module'),
        );

        return response()->json(['message' => 'Setting updated']);
    }

    /**
     * CRUD: Workflows
     */
    public function listWorkflows(Request $request): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        $workflows = ApprovalWorkflow::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->with('steps')
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($workflows);
    }

    public function showWorkflow(Request $request, string $id): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        $workflow = ApprovalWorkflow::with('steps.slaRules')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->findOrFail($id);

        return response()->json(['data' => $workflow]);
    }

    public function createWorkflow(Request $request): JsonResponse
    {
        $request->validate([
            'slug' => 'required|string',
            'name' => 'required|string',
            'description' => 'nullable|string',
            'rejection_target' => 'nullable|in:draft,previous_step,specific_step',
            'rejection_step_id' => 'nullable|uuid',
            'steps' => 'required|array|min:1',
            'steps.*.name' => 'required|string',
            'steps.*.resolver_key' => 'required|string',
            'steps.*.resolver_params' => 'nullable|array',
            'steps.*.approval_type' => 'nullable|in:any,all',
            'steps.*.can_delegate' => 'nullable|boolean',
        ]);

        $tenantId = $request->header('X-Tenant');

        $workflow = ApprovalWorkflow::create([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'slug' => $request->input('slug'),
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'status' => 'draft',
            'rejection_target' => $request->input('rejection_target', 'draft'),
            'rejection_step_id' => $request->input('rejection_step_id'),
        ]);

        foreach ($request->input('steps') as $order => $stepData) {
            ApprovalWorkflowStep::create([
                'id' => \Illuminate\Support\Str::uuid()->toString(),
                'workflow_id' => $workflow->id,
                'order' => $order + 1,
                'name' => $stepData['name'],
                'resolver_key' => $stepData['resolver_key'],
                'resolver_params' => $stepData['resolver_params'] ?? null,
                'approval_type' => $stepData['approval_type'] ?? 'any',
                'can_delegate' => $stepData['can_delegate'] ?? true,
            ]);
        }

        return response()->json(['data' => $workflow->load('steps')], 201);
    }

    /**
     * POST /api/approval-admin/workflows/{id}/publish
     * Atomically publish a workflow (draft → active, retire previous active).
     */
    public function publishWorkflow(Request $request, string $id): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        $workflow = ApprovalWorkflow::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->findOrFail($id);

        if ($workflow->status !== 'draft') {
            return response()->json(['error' => 'Only draft workflows can be published'], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($workflow) {
            // Retire the currently active version
            ApprovalWorkflow::where('tenant_key', $workflow->tenant_key)
                ->where('slug', $workflow->slug)
                ->where('status', 'active')
                ->update(['status' => 'retired']);

            // Activate the new version
            $workflow->status = 'active';
            $workflow->save();
        });

        return response()->json(['data' => $workflow->fresh()]);
    }

    /**
     * CRUD: Rules
     */
    public function listRules(Request $request): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        $rules = ApprovalRule::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->with('workflow')
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($rules);
    }

    public function createRule(Request $request): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        $request->validate([
            'module' => 'required|string',
            'slug' => 'required|string',
            'name' => 'required|string',
            'condition_type' => 'required|in:action,field,field_detail',
            'conditions' => 'required|array',
            'workflow_id' => 'required|uuid|exists:'.config('approval-flow.table_prefix').'workflows,id',
            'priority' => 'nullable|integer|min:1',
        ]);

        // Validate workflow belongs to the same tenant (prevent cross-tenant binding)
        if ($request->input('workflow_id')) {
            $workflow = ApprovalWorkflow::find($request->input('workflow_id'));

            if ($workflow && $workflow->tenant_id !== $tenantId) {
                return response()->json([
                    'error' => 'Workflow does not belong to this tenant',
                ], 403);
            }
        }

        $rule = ApprovalRule::create([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'module' => $request->input('module'),
            'slug' => $request->input('slug'),
            'name' => $request->input('name'),
            'condition_type' => $request->input('condition_type'),
            'conditions' => $request->input('conditions'),
            'workflow_id' => $request->input('workflow_id'),
            'status' => 'draft',
            'priority' => $request->input('priority', 100),
        ]);

        return response()->json(['data' => $rule], 201);
    }

    /**
     * GET /api/approval-admin/metrics
     */
    public function metrics(Request $request): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');
        $module = $request->input('module');
        $limit = (int) $request->input('limit', 24);

        $history = $this->metricsService->getHistory($tenantId, $module, $limit);

        return response()->json(['data' => $history]);
    }

    /**
     * GET /api/approval-admin/audit/verify
     * Verify hash chain integrity.
     */
    public function verifyAudit(Request $request): JsonResponse
    {
        $request->validate(['instance_id' => 'required|uuid']);

        $result = $this->auditService->verifyChain($request->input('instance_id'));

        return response()->json(['data' => $result]);
    }

    /**
     * GET /api/approval-admin/audit/checkpoints
     */
    public function listCheckpoints(Request $request): JsonResponse
    {
        $tenantId = $request->header('X-Tenant');

        $checkpoints = \ESolution\ApprovalFlow\Models\ApprovalAuditCheckpoint::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($checkpoints);
    }
}
