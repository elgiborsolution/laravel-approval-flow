<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Contracts\ApproverResolver;
use ESolution\ApprovalFlow\Contracts\AuthVerifier;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Services\DelegationService;
use ESolution\ApprovalFlow\Services\InstantApprovalService;
use ESolution\ApprovalFlow\Services\WorkflowEngine;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Regression tests for the security/state-machine hardening (each fails on the pre-hardening code).
 */
class SecurityHardeningTest extends TestCase
{
    protected FakeIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->identity = new FakeIdentity;
        $this->app->instance(IdentityResolver::class, $this->identity);
        $this->app->instance(AuthVerifier::class, new AlwaysValidVerifier);

        config([
            'approval-flow.enforce_service_auth' => true,
            'approval-flow.approver_resolvers' => ['users' => ParamApproverResolver::class],
        ]);

        Schema::create('test_docs', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('status_txt')->nullable();
            $t->string('tenant_id')->nullable();
            $t->integer('amount')->default(0);
            $t->timestamps();
        });
    }

    protected function workflow(array $steps, string $slug = 'invoices', ?string $tenant = null, string $rejectionTarget = 'draft'): ApprovalWorkflow
    {
        $wf = ApprovalWorkflow::forceCreate([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenant,
            'slug' => $slug,
            'name' => $slug,
            'status' => 'active',
            'rejection_target' => $rejectionTarget,
        ]);
        foreach ($steps as $i => [$type, $users]) {
            ApprovalWorkflowStep::forceCreate([
                'id' => Str::uuid()->toString(),
                'workflow_id' => $wf->id,
                'order' => $i + 1,
                'name' => 'Step '.($i + 1),
                'resolver_key' => 'users',
                'resolver_params' => ['users' => $users],
                'approval_type' => $type,
            ]);
        }

        return $wf;
    }

    protected function submitAs(string $actor, ApprovalWorkflow $wf, ?string $tenant = null): ApprovalInstance
    {
        $this->identity->id = $actor;
        $this->identity->tenant = $tenant;
        $doc = TestDoc::create(['id' => Str::uuid()->toString(), 'status_txt' => 'draft']);

        return app(WorkflowEngine::class)->submit('invoices', TestDoc::class, $doc->id, $wf->id, null, [], $tenant);
    }

    protected function taskFor(ApprovalInstance $instance, string $user, string $state = 'pending'): ?ApprovalTask
    {
        return ApprovalTask::where('instance_id', $instance->id)->where('assignee_id', $user)->where('state', $state)->first();
    }

    protected function actAs(string $actor): WorkflowEngine
    {
        $this->identity->id = $actor;

        return app(WorkflowEngine::class);
    }

    // ── 1. Instant approval ──────────────────────────────────

    public function test_step1_approver_cannot_instant_approve_multi_step_workflow(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['any', ['a']], ['any', ['b']]]));
        $this->identity->id = 'a';

        $this->expectException(UnauthorizedActionException::class);
        app(InstantApprovalService::class)->instantApprove($instance->id, Str::uuid()->toString(), 'pw');
    }

    public function test_instant_approve_with_authority_on_all_steps_updates_host_status(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['any', ['a', 'x']], ['any', ['a']]]));
        $this->identity->id = 'a';

        $result = app(InstantApprovalService::class)->instantApprove($instance->id, Str::uuid()->toString(), 'pw');

        $this->assertSame('approved', $result->state);
        $this->assertSame('approved', TestDoc::find($instance->approvable_id)->status_txt);
    }

    public function test_instant_approve_permission_allows_non_approver_of_later_steps(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['any', ['a']], ['all', ['b', 'c']]]));
        $this->identity->id = 'a';
        $this->actingAs(new GenericUser(['id' => 'a']));
        Gate::define('Approval.Requests.InstantApprove', fn () => true);

        $result = app(InstantApprovalService::class)->instantApprove($instance->id, Str::uuid()->toString(), 'pw');

        $this->assertSame('approved', $result->state);
    }

    // ── 2. Workflow selection ────────────────────────────────

    public function test_submit_rejects_workflow_of_another_tenant(): void
    {
        $foreign = $this->workflow([['any', ['a']]], 'invoices', 'tenant-b');

        $this->expectException(UnauthorizedActionException::class);
        $this->submitAs('req', $foreign, 'tenant-a');
    }

    public function test_submit_endpoint_ignores_client_workflow_id(): void
    {
        $strong = $this->workflow([['any', ['a']], ['any', ['b']]], 'invoices');
        $weak = $this->workflow([['any', ['req2']]], 'other-module');
        $this->identity->id = 'req';

        $response = $this->postJson('/api/approval/submit', [
            'module' => 'invoices',
            'approvable_type' => TestDoc::class,
            'approvable_id' => Str::uuid()->toString(),
            'workflow_id' => $weak->id,
        ]);

        $response->assertStatus(201);
        $this->assertSame($strong->id, $response->json('data.workflow_id'));
    }

    protected function rule(ApprovalWorkflow $wf, int $priority, string $type, array $conditions): void
    {
        ApprovalRule::create([
            'id' => Str::uuid()->toString(), 'module' => 'invoices', 'slug' => "r{$priority}", 'name' => "r{$priority}",
            'condition_type' => $type, 'conditions' => $conditions, 'workflow_id' => $wf->id,
            'status' => 'active', 'priority' => $priority,
        ]);
    }

    public function test_submit_routes_on_server_side_model_data_not_client_data(): void
    {
        config(['approval-flow.approvable_types' => ['doc' => TestDoc::class], 'approval-flow.default_mode' => 'regular']);
        $strong = $this->workflow([['any', ['a']], ['any', ['b']]], 'strong');
        $weak = $this->workflow([['any', ['a']]], 'weak');
        $this->rule($strong, 1, 'field', ['field' => 'amount', 'operator' => '>', 'value' => 1000]);
        $this->rule($weak, 2, 'action', ['action' => 'create']);
        $doc = TestDoc::create(['id' => Str::uuid()->toString(), 'amount' => 5000]);
        $this->identity->id = 'req';

        $response = $this->postJson('/api/approval/submit', [
            'module' => 'invoices', 'approvable_type' => 'doc', 'approvable_id' => $doc->id,
            'action' => 'create', 'data' => ['amount' => 1],
        ]);

        $response->assertStatus(201);
        $this->assertSame($strong->id, $response->json('data.workflow_id'));
    }

    public function test_submit_rule_routing_rejects_unregistered_type_and_foreign_tenant_model(): void
    {
        $this->workflow([['any', ['a']]]);
        $doc = TestDoc::create(['id' => Str::uuid()->toString(), 'tenant_id' => 'tenant-b']);
        $this->identity->id = 'req';
        $this->identity->tenant = 'tenant-a';
        $payload = ['module' => 'invoices', 'approvable_type' => TestDoc::class, 'approvable_id' => $doc->id, 'action' => 'create'];

        $this->postJson('/api/approval/submit', $payload)->assertStatus(422);

        config(['approval-flow.approvable_types' => ['doc' => TestDoc::class]]);
        $this->postJson('/api/approval/submit', $payload)->assertStatus(404);
    }

    // ── 3. Self-approval ─────────────────────────────────────

    public function test_requester_gets_no_task_on_own_request(): void
    {
        $instance = $this->submitAs('a', $this->workflow([['any', ['a', 'b']]]));

        $this->assertNull($this->taskFor($instance, 'a'));
        $this->assertNotNull($this->taskFor($instance, 'b'));
    }

    public function test_requester_cannot_approve_own_request_task(): void
    {
        $instance = $this->submitAs('a', $this->workflow([['any', ['b']]]));
        $task = $this->taskFor($instance, 'b');
        $task->forceFill(['assignee_id' => 'a'])->save();

        $this->expectException(UnauthorizedActionException::class);
        $this->actAs('a')->approve($task->id);
    }

    public function test_task_cannot_be_delegated_to_requester(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['any', ['b']]]));
        $this->identity->id = 'b';

        $this->expectException(UnauthorizedActionException::class);
        app(DelegationService::class)->delegateTask($this->taskFor($instance, 'b')->id, 'user', 'req');
    }

    public function test_self_approval_can_be_allowed_by_config(): void
    {
        config(['approval-flow.allow_self_approval' => true]);
        $instance = $this->submitAs('a', $this->workflow([['any', ['a']]]));

        $this->actAs('a')->approve($this->taskFor($instance, 'a')->id);

        $this->assertSame('approved', $instance->fresh()->state);
    }

    // ── 5. State machine ─────────────────────────────────────

    public function test_any_step_completion_expires_sibling_tasks(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['any', ['a', 'b']], ['any', ['c']]]));

        $this->actAs('a')->approve($this->taskFor($instance, 'a')->id);

        $this->assertNull($this->taskFor($instance, 'b'));
        $this->assertNotNull($this->taskFor($instance, 'b', 'expired'));
    }

    public function test_rejection_expires_sibling_tasks(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['all', ['a', 'b']]]));
        $bTask = $this->taskFor($instance, 'b');

        $this->actAs('a')->reject($this->taskFor($instance, 'a')->id);

        $this->assertSame('expired', $bTask->fresh()->state);
        $this->expectException(\RuntimeException::class);
        $this->actAs('b')->approve($bTask->id);
    }

    public function test_stale_task_from_earlier_round_cannot_advance_after_reject_back(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['any', ['a', 'b']], ['any', ['c']]], rejectionTarget: 'previous_step'));
        $staleB = $this->taskFor($instance, 'b');

        $this->actAs('a')->approve($this->taskFor($instance, 'a')->id);
        $this->actAs('c')->reject($this->taskFor($instance, 'c')->id);

        try {
            $this->actAs('b')->approve($staleB->id);
            $this->fail('Stale task from an earlier round was approvable');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(UnauthorizedActionException::class, $e);
        }

        $instance->refresh();
        $this->assertSame('pending', $instance->state);
        $this->assertSame(1, $instance->currentStep->order);
        $this->assertNotNull($this->taskFor($instance, 'b')); // fresh round-2 task
    }

    public function test_all_step_waits_for_every_approver_in_current_round(): void
    {
        $instance = $this->submitAs('req', $this->workflow([['all', ['a', 'b']]]));

        $this->actAs('a')->approve($this->taskFor($instance, 'a')->id);
        $this->assertSame('pending', $instance->fresh()->state);

        $this->actAs('b')->approve($this->taskFor($instance, 'b')->id);
        $this->assertSame('approved', $instance->fresh()->state);
        $this->assertSame('approved', TestDoc::find($instance->approvable_id)->status_txt);
    }
}

class FakeIdentity implements IdentityResolver
{
    public string $id = 'system';

    public ?string $tenant = null;

    public function getActorType(): string
    {
        return 'user';
    }

    public function getActorId(): string
    {
        return $this->id;
    }

    public function getTenantId(): ?string
    {
        return $this->tenant;
    }
}

class ParamApproverResolver implements ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return array_map(fn ($u) => ['type' => 'user', 'id' => $u], $params['users'] ?? []);
    }
}

class AlwaysValidVerifier implements AuthVerifier
{
    public function createChallenge(string $actorType, string $actorId, string $payloadHash): array
    {
        return ['challenge_id' => Str::uuid()->toString()];
    }

    public function verify(string $challengeId, string $response): bool
    {
        return true;
    }
}

class TestDoc extends Model
{
    protected $table = 'test_docs';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}
