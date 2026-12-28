<?php

namespace ESolution\ApprovalFlow\Http\Controllers;

use Dedoc\Scramble\Attributes\QueryParameter;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Drivers\RequesterSuperiorApproverResolver;
use ESolution\ApprovalFlow\Models\ApprovalAuditCheckpoint;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Services\AuditService;
use ESolution\ApprovalFlow\Services\ConfigResolver;
use ESolution\ApprovalFlow\Services\MetricsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApprovalAdminController extends Controller
{
    public function __construct(
        protected ConfigResolver $configResolver,
        protected AuditService $auditService,
        protected MetricsService $metricsService,
        protected IdentityResolver $identityResolver,
    ) {}

    /** TenantResolver::current(): the user's tenant, or an X-Tenant/route tenant the gate allows on these routes. */
    protected function tenantId(): ?string
    {
        return $this->identityResolver->getTenantId();
    }

    /** Scope a query to the caller's tenant (null tenant = system rows only). */
    protected function scopeTenant($query)
    {
        $tenantId = $this->tenantId();

        return $tenantId === null ? $query->whereNull('tenant_id') : $query->where('tenant_id', $tenantId);
    }

    /**
     * GET /api/approval-admin/settings
     * Show the effective approval mode for the caller's tenant.
     */
    public function listSettings(Request $request): JsonResponse
    {
        $settings = ['mode' => $this->configResolver->resolveMode($this->tenantId())];

        return ApiResponse::enabled() ? ApiResponse::success($settings) : response()->json(['data' => $settings]);
    }

    /**
     * PUT /api/approval-admin/settings
     * Set a setting for the caller's tenant (optionally per module).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $request->validate([
            'key' => 'required|string',
            'value' => 'required|string',
            'module' => 'nullable|string',
        ]);

        $tenantId = $this->tenantId();

        $this->configResolver->set(
            key: $request->input('key'),
            value: $request->input('value'),
            tenantId: $tenantId,
            module: $request->input('module'),
        );

        return ApiResponse::enabled() ? ApiResponse::success(null, 'Setting updated') : response()->json(['message' => 'Setting updated']);
    }

    /**
     * List workflows (with steps), newest first, 20 per page.
     */
    public function listWorkflows(Request $request): JsonResponse
    {
        $workflows = ApprovalWorkflow::query()
            ->tap(fn ($q) => $this->scopeTenant($q))
            ->with('steps')
            ->orderByDesc('created_at')
            ->paginate(20);

        return ApiResponse::enabled() ? ApiResponse::paginated($workflows) : response()->json($workflows);
    }

    /**
     * Show a workflow with its steps and SLA rules.
     */
    public function showWorkflow(Request $request, string $id): JsonResponse
    {
        $workflow = ApprovalWorkflow::with('steps.slaRules')
            ->tap(fn ($q) => $this->scopeTenant($q))
            ->findOrFail($id);

        return ApiResponse::enabled() ? ApiResponse::success($workflow) : response()->json(['data' => $workflow]);
    }

    /**
     * Create a draft workflow with its steps.
     */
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
            'steps.*.resolver_key' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value) && self::needsSuperiorCallback($value)) {
                    $fail(self::SUPERIOR_MISSING);
                }
            }],
            'steps.*.resolver_params' => 'nullable|array',
            'steps.*.approval_type' => 'nullable|in:any,all',
            'steps.*.can_delegate' => 'nullable|boolean',
            'options' => 'nullable|array',
            'steps.*.options' => 'nullable|array',
            'steps.*.options.key' => 'nullable|string|max:64|distinct',
            'steps.*.options.label' => 'nullable|string|max:255',
            'steps.*.options.permission' => ['nullable', 'string', 'max:191', 'regex:'.ApprovalFlow::PERMISSION_PATTERN],
            'steps.*.options.checklist' => 'nullable|array|max:100',
            'steps.*.options.checklist.*' => [function (string $attribute, mixed $value, \Closure $fail) {
                $key = is_array($value) ? ($value['key'] ?? null) : $value;
                if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $key)
                    || (is_array($value) && (! is_string($value['label'] ?? '') || ! is_bool($value['required'] ?? true)))) {
                    $fail('Each checklist item is a key string or {key, label?, required?: bool}.');
                }
            }],
            ...self::sharedOptionRules('options'),
            ...self::sharedOptionRules('steps.*.options'),
            'steps.*.options.allow_return' => ['nullable', 'boolean', function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                $index = (int) explode('.', $attribute)[1];
                $max = $request->input("steps.{$index}.options.max_resubmits", $request->input('options.max_resubmits'));
                if ($value && $max !== null && (int) $max === 0) {
                    $fail('allow_return needs max_resubmits above 0 (a returned request could only be cancelled).');
                }
            }],
        ]);

        $tenantId = $this->tenantId();

        $workflow = ApprovalWorkflow::create([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'slug' => $request->input('slug'),
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'status' => 'draft',
            'rejection_target' => $request->input('rejection_target', 'draft'),
            'rejection_step_id' => $request->input('rejection_step_id'),
            'options' => self::onlyOptions($request->input('options'), false),
        ]);

        foreach ($request->input('steps') as $order => $stepData) {
            ApprovalWorkflowStep::create([
                'id' => Str::uuid()->toString(),
                'workflow_id' => $workflow->id,
                'order' => $order + 1,
                'name' => $stepData['name'],
                'resolver_key' => $stepData['resolver_key'],
                'resolver_params' => $stepData['resolver_params'] ?? null,
                'approval_type' => $stepData['approval_type'] ?? 'any',
                'can_delegate' => $stepData['can_delegate'] ?? true,
                'options' => self::onlyOptions($stepData['options'] ?? null, true),
            ]);
        }

        return ApiResponse::enabled() ? ApiResponse::created($workflow->load('steps')) : response()->json(['data' => $workflow->load('steps')], 201);
    }

    /**
     * POST /api/approval-admin/workflows/{id}/publish
     * Atomically publish a workflow (draft → active, retire previous active).
     */
    public function publishWorkflow(Request $request, string $id): JsonResponse
    {
        $workflow = ApprovalWorkflow::query()
            ->tap(fn ($q) => $this->scopeTenant($q))
            ->findOrFail($id);

        if ($workflow->status !== 'draft') {
            return ApiResponse::enabled() ? ApiResponse::error('Only draft workflows can be published', 422) : response()->json(['error' => 'Only draft workflows can be published'], 422);
        }
        if ($workflow->steps()->pluck('resolver_key')->contains(fn ($key) => self::needsSuperiorCallback((string) $key))) {
            return ApiResponse::enabled() ? ApiResponse::error(self::SUPERIOR_MISSING, 422) : response()->json(['error' => self::SUPERIOR_MISSING], 422);
        }

        DB::transaction(function () use ($workflow) {
            // Retire the currently active version
            ApprovalWorkflow::where('tenant_key', $workflow->tenant_key)
                ->where('slug', $workflow->slug)
                ->where('status', 'active')
                ->update(['status' => 'retired']);

            // Activate the new version
            $workflow->status = 'active';
            $workflow->save();
        });

        return ApiResponse::enabled() ? ApiResponse::success($workflow->fresh()) : response()->json(['data' => $workflow->fresh()]);
    }

    /**
     * List rules (with workflow), newest first, 20 per page.
     */
    public function listRules(Request $request): JsonResponse
    {
        $rules = ApprovalRule::query()
            ->tap(fn ($q) => $this->scopeTenant($q))
            ->with('workflow')
            ->orderByDesc('created_at')
            ->paginate(20);

        return ApiResponse::enabled() ? ApiResponse::paginated($rules) : response()->json($rules);
    }

    /**
     * Create a draft rule that routes a module to a workflow.
     */
    public function createRule(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();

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
                return ApiResponse::enabled()
                    ? ApiResponse::error('Workflow does not belong to this tenant', 403)
                    : response()->json(['error' => 'Workflow does not belong to this tenant'], 403);
            }
        }

        $rule = ApprovalRule::create([
            'id' => Str::uuid()->toString(),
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

        return ApiResponse::enabled() ? ApiResponse::created($rule) : response()->json(['data' => $rule], 201);
    }

    /**
     * POST /api/approval-admin/rules/{id}/activate
     * Draft rule → active. Its workflow must be active and in the caller's tenant.
     */
    public function activateRule(string $id): JsonResponse
    {
        $rule = ApprovalRule::query()->tap(fn ($q) => $this->scopeTenant($q))->findOrFail($id);

        if ($rule->status !== 'draft') {
            return ApiResponse::enabled() ? ApiResponse::error('Only draft rules can be activated', 422) : response()->json(['error' => 'Only draft rules can be activated'], 422);
        }

        $workflowOk = ApprovalWorkflow::active()->tap(fn ($q) => $this->scopeTenant($q))->whereKey($rule->workflow_id)->exists();
        if (! $workflowOk) {
            return ApiResponse::enabled() ? ApiResponse::error('The rule\'s workflow must be active and belong to this tenant', 422) : response()->json(['error' => 'The rule\'s workflow must be active and belong to this tenant'], 422);
        }

        // One active version per (tenant, module, slug): retire the previous one
        DB::transaction(function () use ($rule) {
            ApprovalRule::where('tenant_key', $rule->tenant_key)
                ->where('module', $rule->module)
                ->where('slug', $rule->slug)
                ->where('status', 'active')
                ->update(['status' => 'retired']);

            $rule->status = 'active';
            $rule->save();
        });

        return ApiResponse::enabled() ? ApiResponse::success($rule->fresh()) : response()->json(['data' => $rule->fresh()]);
    }

    /**
     * GET /api/approval-admin/metrics
     * List approval metric snapshots, newest first.
     */
    #[QueryParameter('limit', 'Number of snapshots to return.', type: 'int', default: 24)]
    public function metrics(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $module = $request->input('module');
        $limit = (int) $request->input('limit', 24);

        $history = $this->metricsService->getHistory($tenantId, $module, $limit);

        return ApiResponse::enabled() ? ApiResponse::success($history) : response()->json(['data' => $history]);
    }

    /**
     * GET /api/approval-admin/audit/verify
     * Verify hash chain integrity.
     */
    public function verifyAudit(Request $request): JsonResponse
    {
        $request->validate(['instance_id' => 'required|uuid']);

        $this->scopeTenant(ApprovalInstance::query())->findOrFail($request->input('instance_id'));

        $result = $this->auditService->verifyChain($request->input('instance_id'));

        return ApiResponse::enabled() ? ApiResponse::success($result) : response()->json(['data' => $result]);
    }

    /**
     * GET /api/approval-admin/audit/checkpoints
     * List audit anchor checkpoints.
     */
    public function listCheckpoints(Request $request): JsonResponse
    {
        $checkpoints = ApprovalAuditCheckpoint::query()
            ->tap(fn ($q) => $this->scopeTenant($q))
            ->orderByDesc('created_at')
            ->paginate(20);

        return ApiResponse::enabled() ? ApiResponse::paginated($checkpoints) : response()->json($checkpoints);
    }

    /** 2.1 options valid on a workflow (defaults) and on a step. */
    private const SHARED_OPTIONS = ['allow_return', 'reason_required_on_reject', 'reason_required_on_return', 'resubmit_to', 'max_resubmits'];

    /** @return array<string, string> */
    private static function sharedOptionRules(string $prefix): array
    {
        return [
            "{$prefix}.allow_return" => 'nullable|boolean',
            "{$prefix}.reason_required_on_reject" => 'nullable|boolean',
            "{$prefix}.reason_required_on_return" => 'nullable|boolean',
            "{$prefix}.resubmit_to" => 'nullable|in:returned_step,first_step',
            "{$prefix}.max_resubmits" => 'nullable|integer|min:0|max:100',
        ];
    }

    /**
     * Known option keys only (unknown keys are dropped), null when none.
     *
     * @return array<string, mixed>|null
     */
    private static function onlyOptions(mixed $options, bool $step): ?array
    {
        $keys = $step ? [...self::SHARED_OPTIONS, 'key', 'label', 'permission', 'checklist'] : self::SHARED_OPTIONS;
        $kept = is_array($options) ? array_filter(array_intersect_key($options, array_flip($keys)), fn ($v) => $v !== null) : [];

        return $kept ?: null;
    }

    private const SUPERIOR_MISSING = 'The requester_superior resolver needs ApprovalFlow::resolveSuperiorUsing() registered in a service provider.';

    /** A step using the requester_superior resolver while the app registered no superior callback. */
    private static function needsSuperiorCallback(string $resolverKey): bool
    {
        $class = config("approval-flow.approver_resolvers.{$resolverKey}");

        return is_string($class) && is_a($class, RequesterSuperiorApproverResolver::class, true) && ApprovalFlow::superiorResolver() === null;
    }
}
