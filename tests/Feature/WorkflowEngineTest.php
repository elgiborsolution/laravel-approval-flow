<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Services\WorkflowEngine;
use ESolution\ApprovalFlow\Tests\TestCase;

class WorkflowEngineTest extends TestCase
{
    protected WorkflowEngine $engine;

    protected string $workflowId;

    protected string $stepId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(WorkflowEngine::class);
        $this->seedWorkflow();
    }

    protected function seedWorkflow(): void
    {
        $workflow = ApprovalWorkflow::forceCreate([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'slug' => 'test-workflow',
            'name' => 'Test Workflow',
            'status' => 'active',
            'rejection_target' => 'draft',
        ]);
        $this->workflowId = $workflow->id;

        $step = ApprovalWorkflowStep::forceCreate([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'workflow_id' => $this->workflowId,
            'order' => 1,
            'name' => 'Manager Approval',
            'resolver_key' => 'test',
            'approval_type' => 'any',
        ]);
        $this->stepId = $step->id;

        // Register a test approver resolver
        config([
            'approval-flow.approver_resolvers' => [
                'test' => TestApproverResolver::class,
            ],
        ]);
    }

    public function test_check_approval_required_returns_false_when_mode_none(): void
    {
        config(['approval-flow.approval_flow' => 'none']);

        $result = $this->engine->checkApprovalRequired('invoices', 'create');

        $this->assertFalse($result['required']);
        $this->assertEquals('none', $result['mode']);
    }

    public function test_submit_creates_instance_and_tasks(): void
    {
        $approvableId = \Illuminate\Support\Str::uuid()->toString();

        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: $approvableId,
            workflowId: $this->workflowId,
        );

        $this->assertInstanceOf(ApprovalInstance::class, $instance);
        $this->assertEquals('pending', $instance->state);
        $this->assertEquals($this->workflowId, $instance->workflow_id);
        $this->assertEquals($this->stepId, $instance->current_step_id);

        // Tasks should be created
        $tasks = ApprovalTask::where('instance_id', $instance->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertEquals('pending', $tasks->first()->state);
        $this->assertEquals('user', $tasks->first()->assignee_type);
    }

    public function test_approve_task_transitions_correctly(): void
    {
        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $task = ApprovalTask::where('instance_id', $instance->id)->first();

        $approved = $this->engine->approve(
            taskId: $task->id,
            comment: 'LGTM',
        );

        $this->assertEquals('approved', $approved->state);
        $this->assertNotNull($approved->acted_at);
        $this->assertEquals('LGTM', $approved->comment);

        // Instance should be completed (single step workflow)
        $instance->refresh();
        $this->assertEquals('approved', $instance->state);
    }

    public function test_reject_task_transitions_to_rejected(): void
    {
        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $task = ApprovalTask::where('instance_id', $instance->id)->first();

        $rejected = $this->engine->reject(
            taskId: $task->id,
            comment: 'Needs revision',
        );

        $this->assertEquals('rejected', $rejected->state);
        $this->assertEquals('Needs revision', $rejected->comment);

        $instance->refresh();
        $this->assertEquals('rejected', $instance->state);
    }

    public function test_approve_already_acted_task_throws(): void
    {
        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $task = ApprovalTask::where('instance_id', $instance->id)->first();

        $this->engine->approve(taskId: $task->id);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not pending');
        $this->engine->approve(taskId: $task->id);
    }

    public function test_idempotency_returns_same_task(): void
    {
        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $task = ApprovalTask::where('instance_id', $instance->id)->first();
        $idemKey = 'unique-idempotency-key-123';

        $first = $this->engine->approve(taskId: $task->id, idempotencyKey: $idemKey);
        $second = $this->engine->approve(taskId: $task->id, idempotencyKey: $idemKey);

        $this->assertEquals($first->id, $second->id); // Same task returned
    }

    public function test_cancel_stops_pending_instance(): void
    {
        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $cancelled = $this->engine->cancel($instance->id, 'Changed mind');

        $this->assertEquals('cancelled', $cancelled->state);

        // Tasks should be expired
        $tasks = ApprovalTask::where('instance_id', $instance->id)->get();
        $this->assertTrue($tasks->every(fn ($t) => $t->state === 'expired'));
    }

    public function test_get_status_returns_full_info(): void
    {
        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $status = $this->engine->getStatus($instance->id);

        $this->assertEquals('pending', $status['state']);
        $this->assertEquals('Test Workflow', $status['workflow']);
        $this->assertEquals('Manager Approval', $status['current_step']);
        $this->assertNotEmpty($status['tasks']);
    }

    public function test_get_pending_tasks_returns_user_tasks(): void
    {
        $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        $tasks = $this->engine->getPendingTasks('user', 'test-approver-1');

        $this->assertCount(1, $tasks);
        $this->assertEquals('pending', $tasks->first()->state);
    }

    public function test_multi_step_workflow_advances(): void
    {
        // Add a second step
        $step2 = ApprovalWorkflowStep::forceCreate([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'workflow_id' => $this->workflowId,
            'order' => 2,
            'name' => 'Director Approval',
            'resolver_key' => 'test',
            'approval_type' => 'any',
        ]);

        $instance = $this->engine->submit(
            module: 'invoices',
            approvableType: 'App\\Models\\Invoice',
            approvableId: \Illuminate\Support\Str::uuid()->toString(),
            workflowId: $this->workflowId,
        );

        // Approve step 1
        $task1 = ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $this->stepId)->first();
        $this->engine->approve(taskId: $task1->id);

        // Instance should advance to step 2
        $instance->refresh();
        $this->assertEquals('pending', $instance->state);
        $this->assertEquals($step2->id, $instance->current_step_id);

        // Step 2 tasks should exist
        $task2 = ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $step2->id)->first();
        $this->assertNotNull($task2);
        $this->assertEquals('pending', $task2->state);

        // Approve step 2
        $this->engine->approve(taskId: $task2->id);

        $instance->refresh();
        $this->assertEquals('approved', $instance->state);
    }
}

/**
 * Simple test approver resolver for unit tests.
 */
class TestApproverResolver implements \ESolution\ApprovalFlow\Contracts\ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return [
            ['type' => 'user', 'id' => 'test-approver-1'],
        ];
    }
}
