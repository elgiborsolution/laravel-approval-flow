<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ApprovalControllerTest extends TestCase
{
    protected string $workflowId;

    protected string $stepId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorkflow();

        // Bind a test identity resolver matching the test approver
        $this->app->singleton(IdentityResolver::class, fn () => new TestIdentityResolver);

        // Submit needs a registered, existing approvable and Approval.Requests.Create
        Schema::create('test_invoices', function ($t) {
            $t->string('id')->primary();
            $t->string('status_txt')->nullable();
            $t->string('tenant_id')->nullable();
            $t->timestamps();
        });
        config(['approval-flow.approvable_types' => ['App\\Models\\Invoice' => TestInvoice::class]]);
        Gate::before(fn (?Authenticatable $u = null) => true);
    }

    protected function newInvoiceId(): string
    {
        return TestInvoice::create(['id' => Str::uuid()->toString()])->id;
    }

    protected function seedWorkflow(): void
    {
        $workflow = ApprovalWorkflow::forceCreate([
            'id' => Str::uuid()->toString(),
            'slug' => 'test-workflow',
            'name' => 'Test Workflow',
            'status' => 'active',
            'rejection_target' => 'draft',
        ]);
        $this->workflowId = $workflow->id;

        $step = ApprovalWorkflowStep::forceCreate([
            'id' => Str::uuid()->toString(),
            'workflow_id' => $this->workflowId,
            'order' => 1,
            'name' => 'Manager Approval',
            'resolver_key' => 'test',
            'approval_type' => 'any',
        ]);
        $this->stepId = $step->id;

        config([
            'approval-flow.approver_resolvers' => [
                'test' => TestApproverResolver::class,
            ],
        ]);
    }

    public function test_submit_endpoint_creates_instance(): void
    {
        $response = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $response->assertStatus(201);
        $response->assertJsonStructure(['data' => ['id', 'state', 'workflow_id']]);
        $response->assertJsonPath('data.state', 'pending');
    }

    public function test_submit_validates_required_fields(): void
    {
        $response = $this->postJson('/api/approval/submit', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['module', 'approvable_type', 'approvable_id']);
    }

    public function test_status_endpoint_returns_instance_state(): void
    {
        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');

        $response = $this->getJson("/api/approval/{$instanceId}/status");

        $response->assertStatus(200);
        $response->assertJsonPath('data.state', 'pending');
        $response->assertJsonPath('data.workflow', 'Test Workflow');
    }

    public function test_approve_endpoint_approves_task(): void
    {
        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');

        $task = ApprovalTask::where('instance_id', $instanceId)->first();

        $response = $this->postJson("/api/approval/{$instanceId}/approve", [
            'task_id' => $task->id,
            'comment' => 'Approved!',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.state', 'approved');
    }

    public function test_approve_by_unauthorized_actor_returns_403(): void
    {
        // Enable service-level auth enforcement for this test
        config(['approval-flow.enforce_service_auth' => true]);

        // Bind an identity that does NOT match the task assignee
        $this->app->singleton(IdentityResolver::class, fn () => new UnauthorizedIdentityResolver);

        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');
        $task = ApprovalTask::where('instance_id', $instanceId)->first();

        $response = $this->postJson("/api/approval/{$instanceId}/approve", [
            'task_id' => $task->id,
        ]);

        $response->assertStatus(403);
    }

    public function test_approve_with_wrong_instance_id_returns_422(): void
    {
        // validateTaskBelongsToInstance always enforces (not subject to toggle)
        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');
        $task = ApprovalTask::where('instance_id', $instanceId)->first();

        // Use a different (fake) instance ID in the URL
        $fakeInstanceId = Str::uuid()->toString();

        $response = $this->postJson("/api/approval/{$fakeInstanceId}/approve", [
            'task_id' => $task->id,
        ]);

        $response->assertStatus(422);
    }

    public function test_reject_endpoint_rejects_task(): void
    {
        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');
        $task = ApprovalTask::where('instance_id', $instanceId)->first();

        $response = $this->postJson("/api/approval/{$instanceId}/reject", [
            'task_id' => $task->id,
            'comment' => 'Needs work',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.state', 'rejected');
    }

    public function test_cancel_endpoint_cancels_instance(): void
    {
        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');

        $response = $this->postJson("/api/approval/{$instanceId}/cancel", [
            'comment' => 'No longer needed',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.state', 'cancelled');
    }

    public function test_pending_endpoint_returns_tasks(): void
    {
        $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $response = $this->getJson('/api/approval/pending');

        $response->assertStatus(200);
        $response->assertJsonStructure(['data']);
    }

    public function test_history_endpoint_returns_audit_trail(): void
    {
        $submit = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => $this->newInvoiceId(),
            'workflow_id' => $this->workflowId,
        ]);

        $instanceId = $submit->json('data.id');

        $response = $this->getJson("/api/approval/{$instanceId}/history");

        $response->assertStatus(200);
        $response->assertJsonPath('data.valid', true);
    }
}

/**
 * Test identity resolver matching the TestApproverResolver's assignee.
 */
class TestIdentityResolver implements IdentityResolver
{
    public function getActorType(): string
    {
        return 'user';
    }

    public function getActorId(): string
    {
        return 'test-approver-1';
    }

    public function getTenantId(): ?string
    {
        return null;
    }
}

/**
 * Identity resolver for unauthorized actor tests.
 */
class UnauthorizedIdentityResolver implements IdentityResolver
{
    public function getActorType(): string
    {
        return 'user';
    }

    public function getActorId(): string
    {
        return 'unauthorized-user-999';
    }

    public function getTenantId(): ?string
    {
        return null;
    }
}

class TestInvoice extends Model
{
    protected $table = 'test_invoices';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}
