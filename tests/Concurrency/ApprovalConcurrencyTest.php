<?php

namespace ESolution\ApprovalFlow\Tests\Concurrency;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Services\WorkflowEngine;
use ESolution\ApprovalFlow\Tests\Support\ListResolver;
use ESolution\ApprovalFlow\Tests\Support\Workers;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

/**
 * Real MySQL / PostgreSQL only: 8 approver processes act on the same step at once. The instance row
 * lock must serialize them: an "any" step advances exactly once, an "all" step completes exactly once.
 */
#[Group('concurrency')]
class ApprovalConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        if (! in_array(getenv('TEST_DB_DRIVER'), ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->markTestSkipped('Needs TEST_DB_DRIVER=mysql|mariadb|pgsql (separate connections per process).');
        }
        parent::setUp();
    }

    /** Committed fixtures (workers use their own connections): migrate fresh instead of a wrapping transaction. */
    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->artisan('migrate:fresh'); // leave empty tables for the transactional tests that follow
        }
        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('approval-flow.approver_resolvers', ['list' => ListResolver::class]);
    }

    /** @return array{0: ApprovalInstance, 1: list<string>} */
    private function race(string $approvalType): array
    {
        $wf = ApprovalWorkflow::forceCreate(['id' => Str::uuid()->toString(), 'slug' => 'race', 'name' => 'Race', 'status' => 'active', 'rejection_target' => 'draft']);
        $approvers = array_map(fn ($i) => "u{$i}", range(1, 8));
        foreach ([[$approvalType, $approvers], ['any', ['next1', 'next2']]] as $i => [$type, $users]) {
            ApprovalWorkflowStep::forceCreate(['id' => Str::uuid()->toString(), 'workflow_id' => $wf->id, 'order' => $i + 1, 'name' => 'S'.($i + 1),
                'resolver_key' => 'list', 'resolver_params' => ['users' => $users], 'approval_type' => $type]);
        }
        $instance = app(WorkflowEngine::class)->submit('race', 'race-doc', '1', $wf->id);
        $tasks = ApprovalTask::where('instance_id', $instance->id)->pluck('id')->all();
        $this->assertCount(8, $tasks);

        $results = Workers::run('approve-worker.php', array_map(fn ($id) => [$id], $tasks));

        return [$instance->fresh(), array_column($results, 'result'), $results];
    }

    public function test_eight_approvers_on_an_any_step_advance_it_exactly_once(): void
    {
        [$instance, $results, $raw] = $this->race('any');

        $this->assertSame(1, count(array_keys($results, 'approved')), json_encode($results));
        $this->assertSame(7, count(array_keys($results, 'refused')));
        $this->assertSame(2, $instance->currentStep->order);
        $this->assertSame(2, $instance->version, 'exactly one advance');
        $this->assertSame(2, ApprovalTask::where('instance_id', $instance->id)->where('step_id', $instance->current_step_id)->count(), 'next step tasks created once');
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.step_advanced')->count());
        $this->assertSame(1, ApprovalTask::where('instance_id', $instance->id)->where('state', 'approved')->count());
    }

    public function test_eight_approvers_on_an_all_step_complete_it_exactly_once(): void
    {
        [$instance, $results, $raw] = $this->race('all');

        $this->assertSame(array_fill(0, 8, 'approved'), $results, json_encode($raw));
        $this->assertSame(2, $instance->currentStep->order);
        $this->assertSame(2, $instance->version);
        $this->assertSame(2, ApprovalTask::where('instance_id', $instance->id)->where('step_id', $instance->current_step_id)->count());
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.step_advanced')->count());
    }
}
