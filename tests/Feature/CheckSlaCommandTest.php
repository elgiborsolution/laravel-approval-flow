<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Contracts\SlaAction;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalSlaRule;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Str;

class CheckSlaCommandTest extends TestCase
{
    public static array $escalated = [];

    public static array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$escalated = [];
        self::$tenants = [];
        config()->set('approval-flow.sla_actions', [
            'boom' => FailingSlaAction::class,
            'record' => RecordingSlaAction::class,
        ]);
    }

    /** An overdue pending task on its own step with the given SLA action keys. */
    protected function overdueTask(array $actionKeys, ?string $tenant = null): ApprovalTask
    {
        $workflowId = $this->createWorkflowId();
        $step = ApprovalWorkflowStep::forceCreate([
            'id' => Str::uuid()->toString(), 'workflow_id' => $workflowId,
            'order' => 1, 'name' => 'Step', 'resolver_key' => 'role',
        ]);
        foreach ($actionKeys as $i => $key) {
            ApprovalSlaRule::forceCreate([
                'id' => Str::uuid()->toString(), 'step_id' => $step->id,
                'duration_hours' => 1, 'action_key' => $key, 'priority' => $i,
            ]);
        }
        $instance = ApprovalInstance::create([
            'id' => Str::uuid()->toString(), 'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => Str::uuid()->toString(), 'workflow_id' => $workflowId, 'state' => 'pending',
        ]);

        return ApprovalTask::forceCreate([
            'id' => Str::uuid()->toString(), 'instance_id' => $instance->id, 'step_id' => $step->id,
            'assignee_type' => 'role', 'assignee_id' => 'manager', 'state' => 'pending',
            'due_at' => now()->subHours(3), 'tenant_id' => $tenant,
        ]);
    }

    public function test_failing_action_does_not_stop_other_escalations_and_exits_non_zero(): void
    {
        $bad = $this->overdueTask(['boom', 'record']);
        $good = $this->overdueTask(['record']);

        $this->artisan('approval:check-sla')
            ->expectsOutputToContain('FAILED')
            ->assertExitCode(1);

        // The bad task's next rule and the other task both still ran
        $this->assertEqualsCanonicalizing([$bad->id, $good->id], self::$escalated);
    }

    public function test_exit_code_is_zero_when_all_actions_succeed(): void
    {
        $task = $this->overdueTask(['record']);

        $this->artisan('approval:check-sla')->assertExitCode(0);

        $this->assertSame([$task->id], self::$escalated);
    }

    public function test_actions_run_inside_the_tasks_tenant(): void
    {
        $this->overdueTask(['record'], 't1');
        $this->overdueTask(['record'], 't2');

        $this->artisan('approval:check-sla')->assertExitCode(0);

        $this->assertEqualsCanonicalizing(['t1', 't2'], self::$tenants);
        $this->assertNull(app(IdentityResolver::class)->getTenantId(), 'restored after the run');
    }
}

class FailingSlaAction implements SlaAction
{
    public function execute(string $instanceId, string $taskId, array $params): void
    {
        throw new \RuntimeException('notifier down');
    }
}

class RecordingSlaAction implements SlaAction
{
    public function execute(string $instanceId, string $taskId, array $params): void
    {
        CheckSlaCommandTest::$escalated[] = $taskId;
        CheckSlaCommandTest::$tenants[] = app(IdentityResolver::class)->getTenantId();
    }
}
