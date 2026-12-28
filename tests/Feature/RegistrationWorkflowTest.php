<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ElgiborSolution\Authentication\Traits\HasCustomRole;
use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\ApproverResolver;
use ESolution\ApprovalFlow\Contracts\AuthVerifier;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;
use ESolution\ApprovalFlow\Drivers\PermissionApproverResolver;
use ESolution\ApprovalFlow\Drivers\RequesterSuperiorApproverResolver;
use ESolution\ApprovalFlow\Events\ApprovalCompleted;
use ESolution\ApprovalFlow\Events\ApprovalEvent;
use ESolution\ApprovalFlow\Events\ApprovalRejected;
use ESolution\ApprovalFlow\Events\ApprovalResubmitted;
use ESolution\ApprovalFlow\Events\ApprovalReturned;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalLog;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Services\AuditService;
use ESolution\ApprovalFlow\Services\OutboxProcessor;
use ESolution\ApprovalFlow\Services\WorkflowEngine;
use ESolution\ApprovalFlow\Testing\ApprovalFake;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;

if (! trait_exists(HasCustomRole::class)) {
    require_once __DIR__.'/../Support/laravel-auth-stub.php';
}

/**
 * 2.1 registration-style workflows over HTTP with the secure defaults (identity + tenant required,
 * service auth on): checklist, required reasons, return/resubmit, requester-aware resolvers,
 * per-step permission, rejected/returned events, sync events, the subject timeline.
 */
class RegistrationWorkflowTest extends TestCase
{
    /** @var array<string, list<string>> user id => granted abilities */
    public static array $grants = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('approval-flow.routes.require_identity', true);
        $app['config']->set('approval-flow.routes.api_require_tenant', true);
        $app['config']->set('approval-flow.enforce_service_auth', true);
        $app['config']->set('approval-flow.read_access_level', 'actor');
        $app['config']->set('approval-flow.approvable_types', ['regdoc' => RegDoc::class]);
        $app['config']->set('approval-flow.approver_resolvers', [
            'users' => ParamApproverResolver::class,
            'permission' => PermissionApproverResolver::class,
            'requester_superior' => RequesterSuperiorApproverResolver::class,
            'context_probe' => ContextProbeResolver::class,
            'refs' => RefsResolver::class,
        ]);
        $app['config']->set('auth.providers.users.model', RegUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$grants = [];
        ContextProbeResolver::$seen = null;
        ApprovalFlow::flush();
        Gate::before(fn ($user, string $ability) => in_array($ability, self::$grants[$user->getAuthIdentifier()] ?? [], true) ? true : null);
        foreach (['req' => 't1', 'hrd' => 't1', 'hrd2' => 't1', 'boss' => 't1', 'stranger' => 't1', 'auditor' => 't1', 'other' => 't2'] as $id => $tenant) {
            RegUser::create(['id' => $id, 'tenant_id' => $tenant]);
        }
        self::$grants['req'] = ['Approval.Requests.Create'];
        self::$grants['other'] = ['Approval.Requests.Create'];
    }

    protected function tearDown(): void
    {
        ApprovalFlow::flush();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────

    /**
     * @param  list<array{0: string, 1: array<string, mixed>, 2?: array<string, mixed>}>  $steps  [resolver_key, resolver_params, options]
     * @param  array<string, mixed>|null  $options  workflow options
     */
    protected function workflow(array $steps, ?array $options = null, string $tenant = 't1', string $rejectionTarget = 'draft'): ApprovalWorkflow
    {
        $wf = ApprovalWorkflow::forceCreate([
            'id' => Str::uuid()->toString(), 'tenant_id' => $tenant, 'slug' => 'salesmen', 'name' => 'Salesmen',
            'status' => 'active', 'rejection_target' => $rejectionTarget, 'options' => $options,
        ]);
        foreach ($steps as $i => $step) {
            ApprovalWorkflowStep::forceCreate([
                'id' => Str::uuid()->toString(), 'workflow_id' => $wf->id, 'order' => $i + 1, 'name' => 'Step '.($i + 1),
                'resolver_key' => $step[0], 'resolver_params' => $step[1], 'approval_type' => 'any', 'options' => $step[2] ?? null,
            ]);
        }

        return $wf;
    }

    /** The salesman registration shape: HRD with checklist + return, then the requester's superior. */
    protected function registrationWorkflow(array $hrdOptions = [], ?array $workflowOptions = null): ApprovalWorkflow
    {
        ApprovalFlow::resolveSuperiorUsing(fn (string $requesterId, ?Model $subject) => $requesterId === 'req' ? 'boss' : null);

        return $this->workflow([
            ['users', ['users' => ['hrd', 'hrd2']], $hrdOptions + [
                'key' => 'hrd', 'permission' => 'DataSales.Salesmen.ApproveHrd', 'allow_return' => true,
                'reason_required_on_reject' => true, 'reason_required_on_return' => true,
                'checklist' => [['key' => 'ktp', 'label' => 'Foto KTP', 'required' => true], 'selfie', ['key' => 'npwp', 'label' => 'NPWP', 'required' => false]],
            ]],
            ['requester_superior', [], ['key' => 'admin', 'permission' => 'DataSales.Salesmen.ApproveAdmin']],
        ], $workflowOptions);
    }

    protected function submit(string $as = 'req', string $tenant = 't1'): array
    {
        $doc = RegDoc::create(['id' => Str::uuid()->toString(), 'tenant_id' => $tenant, 'status_txt' => 'draft']);
        $response = $this->as($as)->postJson('/api/approval/submit', ['module' => 'salesmen', 'approvable_type' => 'regdoc', 'approvable_id' => $doc->id]);
        $response->assertStatus(201);

        return [$doc, ApprovalInstance::findOrFail($response->json('data.id'))];
    }

    protected function as(string $user): static
    {
        return $this->actingAs(RegUser::findOrFail($user));
    }

    protected function task(ApprovalInstance $instance, string $user): ApprovalTask
    {
        return ApprovalTask::where('instance_id', $instance->id)->where('assignee_id', $user)->where('state', 'pending')->firstOrFail();
    }

    protected function act(string $user, string $action, ApprovalInstance $instance, array $body = []): TestResponse
    {
        if (in_array($action, ['approve', 'reject', 'return'], true) && ! isset($body['task_id'])) {
            $body['task_id'] = $this->task($instance, $user)->id;
        }

        return $this->as($user)->postJson("/api/approval/{$instance->id}/{$action}", $body);
    }

    protected function allValid(): array
    {
        return ['ktp' => ['valid' => true], 'selfie' => ['valid' => true, 'note' => 'clear']];
    }

    protected function grantHrd(string ...$users): void
    {
        foreach ($users ?: ['hrd', 'hrd2'] as $u) {
            self::$grants[$u][] = 'DataSales.Salesmen.ApproveHrd';
        }
    }

    // ── reason ───────────────────────────────────────────────

    public function test_reject_requires_a_reason_when_the_step_says_so(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();

        $this->act('hrd', 'reject', $instance)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame('pending', $instance->fresh()->state);

        $this->act('hrd', 'reject', $instance, ['reason' => 'KTP blurred'])->assertOk();
        $this->assertSame('rejected', $instance->fresh()->state);
    }

    public function test_reason_requirement_can_come_from_the_workflow_options(): void
    {
        $this->workflow([['users', ['users' => ['hrd']]]], ['reason_required_on_reject' => true]);
        [, $instance] = $this->submit();

        $this->act('hrd', 'reject', $instance, ['comment' => '  '])->assertStatus(422);
        $this->act('hrd', 'reject', $instance, ['comment' => 'legacy field still counts'])->assertOk();
    }

    public function test_reason_required_in_envelope_mode_uses_the_envelope(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();

        $this->act('hrd', 'reject', $instance)->assertStatus(422)
            ->assertJsonPath('status', 422)->assertJsonPath('data', null)->assertJsonStructure(['errors' => ['reason']]);
    }

    // ── checklist ────────────────────────────────────────────

    public function test_approve_requires_every_required_checklist_item_valid(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();

        $this->act('hrd', 'approve', $instance)->assertStatus(422)->assertJsonValidationErrors(['checklist.ktp', 'checklist.selfie']);
        $this->act('hrd', 'approve', $instance, ['checklist' => ['ktp' => ['valid' => false, 'note' => 'blurred'], 'selfie' => ['valid' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors('checklist.ktp');
        $this->act('hrd', 'approve', $instance, ['checklist' => $this->allValid() + ['bogus' => ['valid' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors('checklist.bogus');
        $this->act('hrd', 'approve', $instance, ['checklist' => ['ktp' => ['valid' => 'yes'], 'selfie' => ['valid' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors('checklist.ktp.valid');

        // optional item may be invalid
        $checklist = $this->allValid() + ['npwp' => ['valid' => false, 'note' => 'none yet']];
        $this->act('hrd', 'approve', $instance, ['checklist' => $checklist])->assertOk();

        $instance->refresh();
        $this->assertSame('pending', $instance->state);
        $this->assertSame(2, $instance->currentStep->order);
        $log = ApprovalLog::where('instance_id', $instance->id)->where('action', 'approved')->firstOrFail();
        $this->assertEquals($checklist, $log->metadata['checklist']);
        $this->assertEquals($checklist, ApprovalTask::where('instance_id', $instance->id)->where('state', 'approved')->firstOrFail()->metadata['checklist']);
    }

    public function test_reject_and_return_accept_an_invalid_checklist(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();

        $this->act('hrd', 'reject', $instance, ['reason' => 'bad', 'checklist' => ['ktp' => ['valid' => false, 'note' => 'blurred']]])->assertOk();
        $this->assertEquals(['ktp' => ['valid' => false, 'note' => 'blurred']], ApprovalLog::where('instance_id', $instance->id)->where('action', 'rejected')->firstOrFail()->metadata['checklist']);
    }

    public function test_steps_without_options_behave_like_2_0(): void
    {
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [$doc, $instance] = $this->submit();

        $this->act('hrd', 'reject', $instance)->assertOk();
        $this->assertSame('rejected', $doc->fresh()->status_txt);
    }

    // ── return / resubmit ────────────────────────────────────

    public function test_return_sends_the_request_back_and_resubmit_restarts_at_the_returned_step(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        self::$grants['boss'] = ['DataSales.Salesmen.ApproveAdmin'];
        [$doc, $instance] = $this->submit();
        $this->act('hrd', 'approve', $instance, ['checklist' => $this->allValid()])->assertOk();

        // step 2 has no allow_return
        $this->act('boss', 'return', $instance, ['reason' => 'x'])->assertStatus(422)->assertJsonPath('error', 'APPROVAL_RETURN_NOT_ALLOWED');

        $instance = $this->workflowWithReturnOnStep2($instance);
        $this->act('boss', 'return', $instance)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->act('boss', 'return', $instance, ['reason' => 'Fix the address'])->assertOk()->assertJsonPath('data.state', 'returned');

        $instance->refresh();
        $this->assertSame('returned', $instance->state);
        $this->assertSame('returned', $doc->fresh()->status_txt);
        $this->assertSame(0, ApprovalTask::where('instance_id', $instance->id)->where('state', 'pending')->count());

        // only the requester resubmits; a new submit is refused while returned
        $this->act('boss', 'resubmit', $instance)->assertStatus(403);
        $this->as('req')->postJson('/api/approval/submit', ['module' => 'salesmen', 'approvable_type' => 'regdoc', 'approvable_id' => $doc->id])
            ->assertStatus(409)->assertJsonPath('error', 'APPROVAL_RETURNED');

        $this->act('req', 'resubmit', $instance, ['comment' => 'fixed'])->assertOk()->assertJsonPath('data.state', 'pending');
        $instance->refresh();
        $this->assertSame(2, $instance->currentStep->order);
        $this->assertSame('pending_approval', $doc->fresh()->status_txt);
        $this->assertNotNull($this->task($instance, 'boss'));
        $this->act('req', 'resubmit', $instance)->assertStatus(409)->assertJsonPath('error', 'APPROVAL_NOT_RETURNED');

        $types = ApprovalOutbox::orderBy('created_at')->pluck('event_type')->all();
        $this->assertContains('approval.returned', $types);
        $this->assertContains('approval.resubmitted', $types);
    }

    protected function workflowWithReturnOnStep2(ApprovalInstance $instance): ApprovalInstance
    {
        $step = $instance->fresh()->currentStep;
        $step->options = $step->options + ['allow_return' => true, 'reason_required_on_return' => true];
        $step->save();

        return $instance->fresh();
    }

    public function test_resubmit_can_restart_at_the_first_step_and_is_limited(): void
    {
        $this->registrationWorkflow([], ['resubmit_to' => 'first_step', 'max_resubmits' => 1]);
        $this->grantHrd();
        [, $instance] = $this->submit();

        $this->act('hrd', 'return', $instance, ['reason' => 'KTP blurred', 'checklist' => ['ktp' => ['valid' => false]]])->assertOk();
        $this->act('req', 'resubmit', $instance)->assertOk();
        $this->assertSame(1, $instance->fresh()->currentStep->order);
        $this->assertNotNull($this->task($instance, 'hrd2'));

        $this->act('hrd2', 'return', $instance, ['reason' => 'still blurred'])->assertOk();
        $this->act('req', 'resubmit', $instance)->assertStatus(422)->assertJsonPath('error', 'APPROVAL_RESUBMIT_LIMIT');
        $this->assertSame('returned', $instance->fresh()->state);
    }

    public function test_requester_can_cancel_a_returned_request(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [$doc, $instance] = $this->submit();
        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertOk();

        $this->as('req')->postJson("/api/approval/{$instance->id}/cancel")->assertOk();
        $this->assertSame('cancelled', $instance->fresh()->state);
        $this->assertSame('cancelled', $doc->fresh()->status_txt);
    }

    public function test_returned_status_value_is_configurable(): void
    {
        config(['approval-flow.returned_status' => 'revision']);
        $this->registrationWorkflow();
        $this->grantHrd();
        [$doc, $instance] = $this->submit();

        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertOk();
        $this->assertSame('revision', $doc->fresh()->status_txt);
    }

    // ── events ───────────────────────────────────────────────

    public function test_rejected_and_returned_events_carry_step_actor_reason_requester_and_tenant(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();
        $this->act('hrd', 'return', $instance, ['reason' => 'Fix KTP', 'checklist' => ['ktp' => ['valid' => false, 'note' => 'blurred']]])->assertOk();
        $this->act('req', 'resubmit', $instance)->assertOk();
        $this->act('hrd2', 'reject', $instance, ['reason' => 'Fake NIK'])->assertOk();

        Event::fake([ApprovalReturned::class, ApprovalRejected::class, ApprovalResubmitted::class]);
        app(OutboxProcessor::class)->process();

        Event::assertDispatched(ApprovalReturned::class, function (ApprovalReturned $e) use ($instance) {
            return $e->instanceId === $instance->id && $e->state === 'returned' && $e->stepKey === 'hrd'
                && $e->stepId === $instance->workflow->steps[0]->id && $e->actorType === 'user' && $e->actorId === 'hrd'
                && $e->reason === 'Fix KTP' && $e->checklist == ['ktp' => ['valid' => false, 'note' => 'blurred']]
                && $e->requesterId === 'req' && $e->tenantId === 't1' && $e->approvableType === RegDoc::class
                && $e->subject()?->is(RegDoc::find($instance->approvable_id)) && $e->instance()->is($instance);
        });
        Event::assertDispatched(ApprovalResubmitted::class, fn ($e) => $e->actorId === 'req' && $e->state === 'pending');
        Event::assertDispatched(ApprovalRejected::class, fn ($e) => $e->actorId === 'hrd2' && $e->reason === 'Fake NIK' && $e->state === 'rejected' && $e->currentStepId === null);
    }

    public function test_sync_events_dispatch_after_commit_without_the_outbox_worker(): void
    {
        config(['approval-flow.events.sync' => true]);
        $this->workflow([['users', ['users' => ['hrd']]]]);
        Event::fake([ApprovalCompleted::class, ApprovalRejected::class]);

        [, $instance] = $this->submit();
        $this->act('hrd', 'approve', $instance)->assertOk();

        Event::assertDispatched(ApprovalCompleted::class, fn ($e) => $e->instanceId === $instance->id && $e->tenantId === 't1');
        $this->assertSame(0, ApprovalOutbox::whereIn('status', ['pending', 'processing'])->count());
        $this->assertSame([], app(OutboxProcessor::class)->process(), 'nothing left for the worker');
    }

    public function test_a_failing_sync_listener_does_not_fail_the_request_and_the_worker_retries_it(): void
    {
        config(['approval-flow.events.sync' => true]);
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [, $instance] = $this->submit();
        $calls = 0;
        Event::listen(ApprovalCompleted::class, function () use (&$calls) {
            if (++$calls === 1) {
                throw new \RuntimeException('mail server down');
            }
        });

        $this->act('hrd', 'approve', $instance)->assertOk();
        $this->assertSame('approved', $instance->fresh()->state);
        $row = ApprovalOutbox::where('event_type', 'approval.completed')->firstOrFail();
        $this->assertSame('processing', $row->status);

        $this->travel(config('approval-flow.outbox.lease_seconds') + 1)->seconds();
        app(OutboxProcessor::class)->recoverExpiredLeases();
        app(OutboxProcessor::class)->process();
        $this->assertSame('delivered', $row->fresh()->status);
        $this->assertSame(2, $calls);
    }

    // ── resolvers ────────────────────────────────────────────

    public function test_requester_superior_resolver_gets_the_requester_and_the_subject(): void
    {
        $seen = null;
        ApprovalFlow::resolveSuperiorUsing(function (string $requesterId, ?Model $subject, ApprovalContext $context) use (&$seen) {
            $seen = [$requesterId, $subject?->getKey(), $context->tenantId];

            return RegUser::find('boss');
        });
        $this->workflow([['requester_superior', []]]);
        [$doc, $instance] = $this->submit();

        $this->assertSame(['req', $doc->id, 't1'], $seen);
        $this->assertNotNull($this->task($instance, 'boss'));
    }

    public function test_no_superior_flags_the_request_for_attention(): void
    {
        ApprovalFlow::resolveSuperiorUsing(fn () => null);
        $this->workflow([['requester_superior', []]]);
        [, $instance] = $this->submit();

        $this->assertSame(0, ApprovalTask::where('instance_id', $instance->id)->count());
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.needs_attention')->count());
    }

    public function test_permission_resolver_returns_holders_in_the_tenant_only(): void
    {
        self::$grants['hrd'] = self::$grants['hrd2'] = self::$grants['other'] = ['DataSales.Salesmen.ApproveHrd'];
        $this->workflow([['permission', [], ['permission' => 'DataSales.Salesmen.ApproveHrd']]]);
        [, $instance] = $this->submit();

        $this->assertEqualsCanonicalizing(['hrd', 'hrd2'], ApprovalTask::where('instance_id', $instance->id)->pluck('assignee_id')->all());
    }

    public function test_permission_resolver_can_use_an_app_query(): void
    {
        ApprovalFlow::resolvePermissionHoldersUsing(fn (string $permission, ?string $tenant) => $permission === 'X.Y.Z' && $tenant === 't1' ? ['hrd2'] : []);
        $this->workflow([['permission', ['permission' => 'X.Y.Z']]]);
        [, $instance] = $this->submit();

        $this->assertSame(['hrd2'], ApprovalTask::where('instance_id', $instance->id)->pluck('assignee_id')->all());
    }

    public function test_context_aware_resolvers_receive_the_context(): void
    {
        $this->workflow([['context_probe', ['users' => ['hrd']], ['key' => 'probe']]]);
        [$doc, $instance] = $this->submit();

        $ctx = ContextProbeResolver::$seen;
        $this->assertInstanceOf(ApprovalContext::class, $ctx);
        $this->assertSame([$instance->id, 't1', 'user', 'req', RegDoc::class, $doc->id, 'probe'],
            [$ctx->instanceId, $ctx->tenantId, $ctx->requesterType, $ctx->requesterId, $ctx->approvableType, $ctx->approvableId, $ctx->step->key()]);
        $this->assertTrue($ctx->subject()->is($doc));
    }

    // ── per-step permission ──────────────────────────────────

    public function test_acting_on_a_step_requires_its_permission(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd('hrd2');
        [, $instance] = $this->submit();

        $this->act('hrd', 'approve', $instance, ['checklist' => $this->allValid()])->assertStatus(403);
        $this->act('hrd', 'reject', $instance, ['reason' => 'x'])->assertStatus(403);
        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertStatus(403);
        $this->assertSame('pending', $instance->fresh()->state);

        $this->act('hrd2', 'approve', $instance, ['checklist' => $this->allValid()])->assertOk();
    }

    // ── tenant isolation ─────────────────────────────────────

    public function test_return_resubmit_and_timeline_are_404_across_tenants(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [$doc, $instance] = $this->submit();
        self::$grants['other'][] = 'Approval.Requests.View';
        $taskId = $this->task($instance, 'hrd')->id;

        $this->as('other')->postJson("/api/approval/{$instance->id}/return", ['task_id' => $taskId, 'reason' => 'x'])->assertNotFound();
        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertOk();
        $this->as('other')->postJson("/api/approval/{$instance->id}/resubmit")->assertNotFound();
        $this->as('other')->getJson("/api/approval/subjects/regdoc/{$doc->id}")->assertNotFound();
        $this->assertSame('returned', $instance->fresh()->state);
    }

    // ── timeline ─────────────────────────────────────────────

    public function test_timeline_shows_steps_actions_and_what_the_caller_may_do(): void
    {
        ApprovalFlow::resolveActorNamesUsing(fn (array $ids) => array_combine($ids, array_map(fn ($id) => strtoupper($id), $ids)));
        $this->registrationWorkflow();
        $this->grantHrd();
        [$doc, $instance] = $this->submit();
        $this->act('hrd', 'return', $instance, ['reason' => 'Fix KTP', 'checklist' => ['ktp' => ['valid' => false, 'note' => 'blurred']]])->assertOk();
        $this->act('req', 'resubmit', $instance, ['comment' => 'done'])->assertOk();

        $hrdTask = $this->task($instance, 'hrd');
        $json = $this->as('hrd')->getJson("/api/approval/subjects/regdoc/{$doc->id}")->assertOk()->json('data');

        $this->assertSame(['type' => 'regdoc', 'id' => $doc->id], $json['subject']);
        $this->assertSame($instance->id, $json['instance']['id']);
        $this->assertSame('pending', $json['instance']['state']);
        $this->assertSame(1, $json['instance']['resubmit_count']);
        $this->assertSame(5, $json['instance']['max_resubmits']);
        $this->assertSame(['type' => 'user', 'id' => 'req', 'name' => 'REQ'], $json['instance']['submitted_by']);
        $this->assertSame('hrd', $json['current_step']['key']);
        $this->assertSame(['hrd', 'admin'], array_column($json['steps'], 'key'));
        $this->assertSame(['current', 'waiting'], array_column($json['steps'], 'status'));
        $this->assertEquals(['key' => 'selfie', 'label' => 'selfie', 'required' => true], $json['steps'][0]['checklist'][1]);
        $this->assertSame(['reject' => true, 'return' => true], $json['steps'][0]['reason_required']);
        $this->assertTrue($json['steps'][0]['allow_return']);
        $this->assertSame('DataSales.Salesmen.ApproveHrd', $json['steps'][0]['permission']);
        $this->assertContains(['type' => 'user', 'id' => 'hrd', 'name' => 'HRD', 'state' => 'pending', 'acted_at' => null], $json['steps'][0]['approvers']);
        $this->assertSame(['submitted', 'returned', 'resubmitted'], array_column($json['actions'], 'action'));
        $this->assertSame('Fix KTP', $json['actions'][1]['reason']);
        $this->assertEquals(['ktp' => ['valid' => false, 'note' => 'blurred']], $json['actions'][1]['checklist']);
        $this->assertSame('hrd', $json['actions'][1]['step_key']);
        $this->assertSame(['type' => 'user', 'id' => 'hrd', 'name' => 'HRD'], $json['actions'][1]['actor']);
        $this->assertSame('done', $json['actions'][2]['reason']);
        $this->assertSame(['approve', 'reject', 'return', 'cancel'], $json['allowed_actions']);
        $this->assertSame($hrdTask->id, $json['task_id']);

        $requester = $this->as('req')->getJson("/api/approval/subjects/regdoc/{$doc->id}")->assertOk()->json('data');
        $this->assertSame(['cancel'], $requester['allowed_actions']);
        $this->assertNull($requester['task_id']);
    }

    public function test_timeline_authorization(): void
    {
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [$doc, $instance] = $this->submit();
        $url = "/api/approval/subjects/regdoc/{$doc->id}";

        $this->as('stranger')->getJson($url)->assertForbidden();
        self::$grants['auditor'] = ['Approval.Requests.View'];
        $this->as('auditor')->getJson($url)->assertOk()->assertJsonPath('data.allowed_actions', []);
        $this->as('req')->getJson('/api/approval/subjects/unknown/'.$doc->id)->assertNotFound();
        $this->as('req')->getJson('/api/approval/subjects/regdoc/missing')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_timeline_query_count_does_not_grow_with_steps_or_actions(): void
    {
        $count = function (int $steps): int {
            $this->workflow(array_fill(0, $steps, ['users', ['users' => ['hrd', 'hrd2']]]));
            [$doc, $instance] = $this->submit();
            for ($i = 1; $i < $steps; $i++) {
                $this->act($i % 2 ? 'hrd' : 'hrd2', 'approve', $instance)->assertOk();
            }
            $this->as('req');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/approval/subjects/regdoc/{$doc->id}")->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            ApprovalWorkflow::query()->update(['status' => 'retired']);

            return $queries;
        };

        $small = $count(2);
        $large = $count(6);
        $this->assertSame($small, $large, 'timeline queries must not depend on the number of steps/actions');
        $this->assertSame(8, $large, 'subject, instance, workflow, steps, tasks, logs, cycle instances, resubmit count');
    }

    // ── fake / outbox types ──────────────────────────────────

    public function test_approval_fake_captures_the_flow_without_a_worker(): void
    {
        $fake = ApprovalFake::fake();
        $this->registrationWorkflow();
        $this->grantHrd();
        [$doc, $instance] = $this->submit();

        $fake->assertSubmitted($doc);
        $this->assertSame($instance->id, $fake->instanceFor($doc)->id);
        $this->assertNotNull($fake->taskFor($doc, 'hrd'));
        $this->act('hrd', 'return', $instance, ['reason' => 'KTP blurred'])->assertOk();
        $fake->assertReturned($doc, fn (ApprovalReturned $e) => $e->reason === 'KTP blurred' && $e->requesterId === 'req');
        $fake->assertNotDispatched(ApprovalRejected::class, $doc);
        $this->act('req', 'resubmit', $instance)->assertOk();
        $fake->assertResubmitted($doc);
        $this->act('hrd', 'reject', $instance, ['reason' => 'fake'])->assertOk();
        $fake->assertRejected($doc, fn (ApprovalRejected $e) => $e->stepKey === 'hrd');
        $this->assertCount(1, $fake->dispatched(ApprovalRejected::class));

        $this->expectException(AssertionFailedError::class);
        $fake->assertCompleted($doc);
    }

    public function test_registered_hooks_can_be_read_back(): void
    {
        $this->assertNull(ApprovalFlow::actorNamesResolver());
        $names = fn (array $ids) => array_fill_keys($ids, 'Name');
        ApprovalFlow::resolveActorNamesUsing($names);
        $this->assertSame($names, ApprovalFlow::actorNamesResolver());
        ApprovalFlow::flush();
        $this->assertNull(ApprovalFlow::actorNamesResolver());
    }

    public function test_action_event_types_build_from_outbox_rows(): void
    {
        $payload = ['instance_id' => 'i', 'approvable_type' => 'a', 'approvable_id' => '1', 'state' => 'returned', 'current_step_id' => 's',
            'step_id' => 's', 'step_key' => 'hrd', 'actor_type' => 'user', 'actor_id' => '7', 'reason' => 'r', 'checklist' => ['k' => ['valid' => false]],
            'requester_type' => 'user', 'requester_id' => '3'];
        foreach (ApprovalEvent::ACTION_TYPES as $type => $class) {
            $e = ApprovalEvent::fromOutbox($type, $payload, 't1');
            $this->assertInstanceOf($class, $e);
            $this->assertSame(['s', 'hrd', 'user', '7', 'r', ['k' => ['valid' => false]], 'user', '3', 't1'],
                [$e->stepId, $e->stepKey, $e->actorType, $e->actorId, $e->reason, $e->checklist, $e->requesterType, $e->requesterId, $e->tenantId]);
        }
        $this->assertSame(ApprovalEvent::TYPES + ApprovalEvent::ACTION_TYPES, ApprovalEvent::allTypes());
        $this->expectException(\InvalidArgumentException::class);
        ApprovalEvent::fromOutbox('approval.returned', ['checklist' => 'x'] + $payload);
    }

    public function test_sync_events_without_outbox_dispatch_directly(): void
    {
        config(['approval-flow.events.sync' => true, 'approval-flow.outbox.enabled' => false]);
        Event::fake([ApprovalCompleted::class]);
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [, $instance] = $this->submit();
        $this->act('hrd', 'approve', $instance)->assertOk();

        Event::assertDispatched(ApprovalCompleted::class);
        $this->assertSame(0, ApprovalOutbox::count());
    }

    public function test_instant_approval_needs_the_step_permission_of_every_remaining_step(): void
    {
        $this->app->instance(AuthVerifier::class, new AlwaysValidVerifier);
        $this->workflow([['users', ['users' => ['hrd']], ['permission' => 'DataSales.Salesmen.ApproveHrd']]]);
        [, $instance] = $this->submit();

        $this->as('hrd')->postJson("/api/approval/{$instance->id}/instant/verify", ['challenge_id' => Str::uuid()->toString(), 'response' => 'x'])->assertForbidden();
        $this->grantHrd('hrd');
        $this->as('hrd')->postJson("/api/approval/{$instance->id}/instant/verify", ['challenge_id' => Str::uuid()->toString(), 'response' => 'x'])->assertOk();
        $this->assertSame('approved', $instance->fresh()->state);
    }

    // ── review fixes: tenant filter (B1, S5) ─────────────────

    public function test_permission_resolver_never_assigns_users_whose_tenant_cannot_be_resolved(): void
    {
        // rb_users has no tenant_id column: TenantResolver::forUser() is null for everyone, so nobody qualifies.
        config(['auth.providers.users.model' => NoTenantUser::class]);
        NoTenantUser::forceCreate(['id' => 1]);
        NoTenantUser::forceCreate(['id' => 2]);
        self::$grants['1'] = self::$grants['2'] = ['DataSales.Salesmen.ApproveHrd'];
        $this->workflow([['permission', [], ['permission' => 'DataSales.Salesmen.ApproveHrd']]]);
        [, $instance] = $this->submit();

        $this->assertSame(0, ApprovalTask::where('instance_id', $instance->id)->count());
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.needs_attention')->count());
    }

    public function test_permission_resolver_uses_the_tenant_resolvers_user_attribute(): void
    {
        config(['auth.providers.users.model' => NoTenantUser::class, 'elgibor.tenancy.user_attribute' => 'organization_id']);
        NoTenantUser::forceCreate(['id' => 1, 'organization_id' => 't1']);
        NoTenantUser::forceCreate(['id' => 2, 'organization_id' => 't2']);
        self::$grants['1'] = self::$grants['2'] = ['DataSales.Salesmen.ApproveHrd'];
        $this->workflow([['permission', [], ['permission' => 'DataSales.Salesmen.ApproveHrd']]]);
        $doc = RegDoc::create(['id' => Str::uuid()->toString(), 'tenant_id' => 't1', 'status_txt' => 'draft']);
        $instance = app(WorkflowEngine::class)->submit('salesmen', RegDoc::class, $doc->id, null, null, [], 't1');

        $this->assertSame(['1'], ApprovalTask::where('instance_id', $instance->id)->pluck('assignee_id')->all());
    }

    public function test_any_resolver_returning_another_tenants_user_is_filtered_out(): void
    {
        ApprovalFlow::resolveSuperiorUsing(fn () => ['other', 'boss']);
        $this->workflow([['requester_superior', []], ['users', ['users' => ['other']]]]);
        [, $instance] = $this->submit();
        $this->assertSame(['boss'], ApprovalTask::where('instance_id', $instance->id)->pluck('assignee_id')->all());

        ApprovalFlow::resolveSuperiorUsing(fn () => 'other');
        ApprovalWorkflow::query()->update(['status' => 'retired']);
        $this->workflow([['requester_superior', []]]);
        [, $second] = $this->submit();
        $this->assertSame(0, ApprovalTask::where('instance_id', $second->id)->count());
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.needs_attention')->count());
    }

    public function test_a_2_0_resolver_naming_another_tenants_user_leaves_the_request_for_attention(): void
    {
        $this->workflow([['users', ['users' => ['other']]]]);
        [, $instance] = $this->submit();

        $this->assertSame(0, ApprovalTask::where('instance_id', $instance->id)->count());
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.needs_attention')->count());
    }

    public function test_2_0_approvers_whose_tenant_is_unknown_or_who_are_not_users_are_kept(): void
    {
        RegUser::create(['id' => 'free', 'tenant_id' => null]);
        $this->workflow([['refs', ['refs' => [['type' => 'user', 'id' => 'free'], ['type' => 'user', 'id' => 'ghost'], ['type' => 'employee', 'id' => 'e1']]]]]);
        [, $instance] = $this->submit();

        $this->assertEqualsCanonicalizing(['user:free', 'user:ghost', 'employee:e1'],
            ApprovalTask::where('instance_id', $instance->id)->get()->map(fn ($t) => $t->assignee_type.':'.$t->assignee_id)->all());
    }

    public function test_a_user_the_tenancy_gate_lets_into_the_tenant_is_kept(): void
    {
        config(['elgibor.tenancy.gate' => 'Tenancy.Enter']);
        Gate::define('Tenancy.Enter', fn ($user, string $tenant) => $user->getAuthIdentifier() === 'other' && $tenant === 't1');
        $this->workflow([['users', ['users' => ['other']]]]);
        [, $instance] = $this->submit();

        $this->assertSame(['other'], ApprovalTask::where('instance_id', $instance->id)->pluck('assignee_id')->all());
    }

    public function test_superior_callback_output_is_checked_strictly(): void
    {
        RegUser::create(['id' => 'free', 'tenant_id' => null]);
        ApprovalFlow::resolveSuperiorUsing(fn () => [['type' => 'user', 'id' => 'free'], ['type' => 'user', 'id' => 'ghost'], ['type' => 'employee', 'id' => 'e1'], ['type' => 'user', 'id' => 'other'], ['type' => 'user', 'id' => 'boss']]);
        $this->workflow([['requester_superior', []]]);
        [, $instance] = $this->submit();

        $this->assertSame(['boss'], ApprovalTask::where('instance_id', $instance->id)->pluck('assignee_id')->all());
    }

    public function test_delegating_a_closed_task_or_on_a_non_delegable_step_is_a_409(): void
    {
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [, $instance] = $this->submit();
        $task = $this->task($instance, 'hrd')->id;
        ApprovalWorkflowStep::query()->update(['can_delegate' => false]);
        $this->as('hrd')->postJson("/api/approval/{$instance->id}/delegate", ['task_id' => $task, 'delegate_type' => 'user', 'delegate_id' => 'hrd2'])
            ->assertStatus(409)->assertJsonPath('error', 'APPROVAL_TASK_NOT_ACTIONABLE');

        ApprovalWorkflowStep::query()->update(['can_delegate' => true]);
        $this->act('hrd', 'approve', $instance)->assertOk();
        $this->as('hrd')->postJson("/api/approval/{$instance->id}/delegate", ['task_id' => $task, 'delegate_type' => 'user', 'delegate_id' => 'hrd2'])
            ->assertStatus(409)->assertJsonPath('error', 'APPROVAL_TASK_NOT_ACTIONABLE');
    }

    public function test_delegation_uses_the_tenant_resolver(): void
    {
        config(['elgibor.tenancy.gate' => 'Tenancy.Enter']);
        Gate::define('Tenancy.Enter', fn ($user, string $tenant) => $user->getAuthIdentifier() === 'other' && $tenant === 't1');
        RegUser::create(['id' => 'far', 'tenant_id' => 't3']);
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [, $instance] = $this->submit();
        $task = $this->task($instance, 'hrd')->id;

        $this->as('hrd')->postJson("/api/approval/{$instance->id}/delegate", ['task_id' => $task, 'delegate_type' => 'user', 'delegate_id' => 'far'])->assertStatus(422);
        $this->as('hrd')->postJson("/api/approval/{$instance->id}/delegate", ['task_id' => $task, 'delegate_type' => 'user', 'delegate_id' => 'other'])->assertOk();
    }

    // ── permission resolver fast paths (S4) ──────────────────

    public function test_permission_resolver_uses_the_role_permission_tables_when_present(): void
    {
        config(['auth.providers.users.model' => RbacUser::class]);
        $role = DB::table('rbac_roles')->insertGetId([]);
        $perm = DB::table('rbac_permissions')->insertGetId(['name' => 'DataSales.Salesmen.ApproveHrd']);
        DB::table('rbac_role_permissions')->insert(['roles_id' => $role, 'permissions_id' => $perm]);
        RbacUser::forceCreate(['id' => 'h1', 'tenant_id' => 't1', 'roles_id' => $role]);
        RbacUser::forceCreate(['id' => 'h2', 'tenant_id' => 't2', 'roles_id' => $role]);
        RbacUser::forceCreate(['id' => 'n1', 'tenant_id' => 't1', 'roles_id' => null]);
        self::$grants['h1'] = self::$grants['h2'] = ['DataSales.Salesmen.ApproveHrd'];

        $count = function (int $extraUsers): array {
            for ($i = 0; $i < $extraUsers; $i++) {
                RbacUser::forceCreate(['id' => 'x'.Str::random(8), 'tenant_id' => 't1']);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $refs = (new PermissionApproverResolver)->resolve(['permission' => 'DataSales.Salesmen.ApproveHrd'], 't1');
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$refs, $queries];
        };
        [$refs, $few] = $count(0);
        [, $many] = $count(40);

        $this->assertSame([['type' => 'user', 'id' => 'h1']], $refs);
        $this->assertSame($few, $many, 'query count independent of the number of users');
    }

    public function test_permission_resolver_uses_a_spatie_style_permission_scope(): void
    {
        config(['auth.providers.users.model' => ScopedPermissionUser::class]);
        foreach (['s1' => 't1', 's2' => 't1', 's3' => 't2'] as $id => $tenant) {
            ScopedPermissionUser::forceCreate(['id' => $id, 'tenant_id' => $tenant]);
        }
        DB::table('rbac_user_grants')->insert([['user_id' => 's1', 'permission' => 'X.Y.Z'], ['user_id' => 's3', 'permission' => 'X.Y.Z']]);
        self::$grants['s1'] = self::$grants['s3'] = ['X.Y.Z'];
        self::$grants['s2'] = ['X.Y.Z']; // Gate says yes but the scope does not list s2: the scope is the source

        $this->assertSame([['type' => 'user', 'id' => 's1']], (new PermissionApproverResolver)->resolve(['permission' => 'X.Y.Z'], 't1'));
    }

    // ── resubmit limit across instances (S1) ─────────────────

    public function test_cancel_and_submit_again_does_not_reset_the_resubmit_limit(): void
    {
        $this->registrationWorkflow([], ['max_resubmits' => 2]);
        $this->grantHrd();
        [$doc, $instance] = $this->submit();
        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertOk();
        $this->as('req')->postJson("/api/approval/{$instance->id}/cancel")->assertOk(); // counts as one

        $response = $this->as('req')->postJson('/api/approval/submit', ['module' => 'salesmen', 'approvable_type' => 'regdoc', 'approvable_id' => $doc->id])->assertCreated();
        $second = ApprovalInstance::findOrFail($response->json('data.id'));
        $this->act('hrd', 'return', $second, ['reason' => 'x'])->assertOk();
        $this->act('req', 'resubmit', $second)->assertOk(); // two
        $this->act('hrd', 'return', $second, ['reason' => 'x'])->assertOk();
        $this->act('req', 'resubmit', $second)->assertStatus(422)->assertJsonPath('error', 'APPROVAL_RESUBMIT_LIMIT');

        $this->as('req')->postJson("/api/approval/{$second->id}/cancel")->assertOk();
        $this->as('req')->postJson('/api/approval/submit', ['module' => 'salesmen', 'approvable_type' => 'regdoc', 'approvable_id' => $doc->id])
            ->assertStatus(422)->assertJsonPath('error', 'APPROVAL_RESUBMIT_LIMIT');
    }

    public function test_resubmit_limit_restarts_after_an_approved_request(): void
    {
        $this->registrationWorkflow([], ['max_resubmits' => 1]);
        $this->grantHrd();
        self::$grants['boss'] = ['DataSales.Salesmen.ApproveAdmin'];
        [$doc, $instance] = $this->submit();
        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertOk();
        $this->act('req', 'resubmit', $instance)->assertOk();
        $this->act('hrd', 'approve', $instance, ['checklist' => $this->allValid()])->assertOk();
        $this->act('boss', 'approve', $instance)->assertOk();
        $this->assertSame('approved', $instance->fresh()->state);

        // the record is edited later and needs approval again: a fresh budget
        $response = $this->as('req')->postJson('/api/approval/submit', ['module' => 'salesmen', 'approvable_type' => 'regdoc', 'approvable_id' => $doc->id])->assertCreated();
        $second = ApprovalInstance::findOrFail($response->json('data.id'));
        $this->act('hrd', 'return', $second, ['reason' => 'x'])->assertOk();
        $this->assertSame(0, WorkflowEngine::resubmitCount($second));
        $this->act('req', 'resubmit', $second)->assertOk();
        $this->act('hrd', 'return', $second, ['reason' => 'x'])->assertOk();
        $this->act('req', 'resubmit', $second)->assertStatus(422)->assertJsonPath('error', 'APPROVAL_RESUBMIT_LIMIT');
    }

    public function test_role_permission_fast_path_needs_laravel_auths_trait_and_falls_back_on_an_undefined_table(): void
    {
        $role = DB::table('rbac_roles')->insertGetId([]);
        $perm = DB::table('rbac_permissions')->insertGetId(['name' => 'DataSales.Salesmen.ApproveHrd']);
        DB::table('rbac_role_permissions')->insert(['roles_id' => $role, 'permissions_id' => $perm]);
        RbacUser::forceCreate(['id' => 'h1', 'tenant_id' => 't1', 'roles_id' => $role]);
        RbacUser::forceCreate(['id' => 'g1', 'tenant_id' => 't1', 'roles_id' => null]); // Gate::before style grant, no role
        self::$grants['h1'] = self::$grants['g1'] = ['DataSales.Salesmen.ApproveHrd'];
        $resolve = fn () => array_column((new PermissionApproverResolver)->resolve(['permission' => 'DataSales.Salesmen.ApproveHrd'], 't1'), 'id');

        config(['auth.providers.users.model' => RbacUser::class]);
        $this->assertSame(['h1'], $resolve(), 'trait present: indexed query');
        config(['auth.providers.users.model' => RoleLookalikeUser::class]);
        $this->assertEqualsCanonicalizing(['h1', 'g1'], $resolve(), 'role() without the trait: full scan');
        config(['auth.providers.users.model' => BrokenRoleUser::class]);
        if (DB::getDriverName() === 'sqlite') { // SQLite reports a missing table as HY000, not SQLSTATE 42: rethrown
            $this->expectException(QueryException::class);
        }
        $this->assertEqualsCanonicalizing(['h1', 'g1'], $resolve(), 'missing table (42S02 / 42P01): full scan');
    }

    // ── conflicts are 409, not 500 (S2) ──────────────────────

    public function test_acting_on_a_task_that_is_no_longer_actionable_is_a_409(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();
        $hrd2Task = $this->task($instance, 'hrd2')->id;
        $hrdTask = $this->task($instance, 'hrd')->id;
        $this->act('hrd', 'return', $instance, ['reason' => 'x'])->assertOk();

        $this->act('hrd2', 'approve', $instance, ['task_id' => $hrd2Task, 'checklist' => $this->allValid()])
            ->assertStatus(409)->assertJsonPath('error', 'APPROVAL_TASK_NOT_ACTIONABLE');
        $this->act('hrd', 'reject', $instance, ['task_id' => $hrdTask, 'reason' => 'x'])->assertStatus(409);
        $this->act('hrd', 'return', $instance, ['task_id' => $hrdTask, 'reason' => 'x'])->assertStatus(409);

        $this->as('req')->postJson("/api/approval/{$instance->id}/cancel")->assertOk();
        $this->as('req')->postJson("/api/approval/{$instance->id}/cancel")->assertStatus(409)->assertJsonPath('error', 'APPROVAL_CONFLICT');
    }

    public function test_a_concurrent_modification_is_a_409_in_both_envelope_modes(): void
    {
        $this->workflow([['users', ['users' => ['hrd']]], ['users', ['users' => ['hrd2']]]]);
        [, $instance] = $this->submit();
        $this->app->instance(AuditService::class, new VersionBumpingAuditService);
        $this->app->forgetInstance(WorkflowEngine::class);

        $this->act('hrd', 'approve', $instance)->assertStatus(409)->assertJsonPath('error', 'APPROVAL_CONFLICT');
        config(['elgibor.responses.envelope' => true]);
        $this->act('hrd', 'approve', $instance)->assertStatus(409)->assertJsonPath('code', 'APPROVAL_CONFLICT');
    }

    // ── unconfigured requester_superior (S3) ─────────────────

    public function test_requester_superior_without_a_callback_flags_the_request_instead_of_failing(): void
    {
        Exceptions::fake();
        $this->workflow([['users', ['users' => ['hrd']]], ['requester_superior', []]]);
        [, $instance] = $this->submit();

        $this->act('hrd', 'approve', $instance)->assertOk();
        $instance->refresh();
        $this->assertSame(2, $instance->currentStep->order);
        $this->assertSame(1, ApprovalOutbox::where('event_type', 'approval.needs_attention')->count());
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'resolveSuperiorUsing'));
    }

    public function test_admin_refuses_requester_superior_workflows_without_a_callback(): void
    {
        self::$grants['req'] = ['Approval.Workflows.Create', 'Approval.Workflows.Publish'];
        $body = ['slug' => 'sales', 'name' => 'Sales', 'steps' => [['name' => 'Boss', 'resolver_key' => 'requester_superior']]];
        $this->as('req')->postJson('/api/approval-admin/workflows', $body)->assertStatus(422)->assertJsonValidationErrors('steps.0.resolver_key');

        $draft = $this->workflow([['requester_superior', []]]);
        $draft->update(['status' => 'draft']);
        $this->as('req')->postJson("/api/approval-admin/workflows/{$draft->id}/publish")->assertStatus(422);

        ApprovalFlow::resolveSuperiorUsing(fn () => 'boss');
        $this->as('req')->postJson("/api/approval-admin/workflows/{$draft->id}/publish")->assertOk();
        $this->as('req')->postJson('/api/approval-admin/workflows', $body)->assertCreated();
    }

    // ── nits ─────────────────────────────────────────────────

    public function test_checklist_valid_accepts_form_style_booleans(): void
    {
        $this->registrationWorkflow();
        $this->grantHrd();
        [, $instance] = $this->submit();

        $this->act('hrd', 'approve', $instance, ['checklist' => ['ktp' => ['valid' => '1'], 'selfie' => ['valid' => 1]]])->assertOk();
        $this->assertSame(['ktp' => ['valid' => true], 'selfie' => ['valid' => true]], ApprovalLog::where('instance_id', $instance->id)->where('action', 'approved')->firstOrFail()->metadata['checklist'] + []);
    }

    public function test_timeline_shows_the_latest_instance_after_a_same_second_resubmission(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->workflow([['users', ['users' => ['hrd']]]]);
        [$doc, $first] = $this->submit();
        $this->act('hrd', 'reject', $first)->assertOk();
        $second = $this->as('req')->postJson('/api/approval/submit', ['module' => 'salesmen', 'approvable_type' => 'regdoc', 'approvable_id' => $doc->id])->assertCreated()->json('data.id');

        $this->as('req')->getJson("/api/approval/subjects/regdoc/{$doc->id}")->assertOk()->assertJsonPath('data.instance.id', $second);
    }

    public function test_admin_refuses_allow_return_with_zero_resubmits(): void
    {
        self::$grants['req'] = ['Approval.Workflows.Create'];
        $this->as('req')->postJson('/api/approval-admin/workflows', ['slug' => 's', 'name' => 'S', 'options' => ['max_resubmits' => 0],
            'steps' => [['name' => 'HRD', 'resolver_key' => 'users', 'options' => ['allow_return' => true]]]])
            ->assertStatus(422)->assertJsonValidationErrors('steps.0.options.allow_return');
    }

    // ── admin ────────────────────────────────────────────────

    public function test_admin_can_create_a_workflow_with_options_and_rejects_bad_ones(): void
    {
        self::$grants['req'][] = 'Approval.Workflows.Create';
        $step = ['name' => 'HRD', 'resolver_key' => 'permission', 'options' => [
            'key' => 'hrd', 'permission' => 'DataSales.Salesmen.ApproveHrd', 'allow_return' => true,
            'checklist' => [['key' => 'ktp', 'label' => 'KTP', 'required' => true], 'selfie'],
        ]];

        $this->as('req')->postJson('/api/approval-admin/workflows', ['slug' => 'sales', 'name' => 'Sales', 'options' => ['max_resubmits' => 3], 'steps' => [$step]])
            ->assertCreated()->assertJsonPath('data.options.max_resubmits', 3)->assertJsonPath('data.steps.0.options.key', 'hrd');

        $bad = $step;
        $bad['options']['permission'] = 'ApproveHrd';
        $this->as('req')->postJson('/api/approval-admin/workflows', ['slug' => 's2', 'name' => 'S', 'steps' => [$bad]])
            ->assertStatus(422)->assertJsonValidationErrors('steps.0.options.permission');
        $this->as('req')->postJson('/api/approval-admin/workflows', ['slug' => 's3', 'name' => 'S', 'options' => ['resubmit_to' => 'nowhere'], 'steps' => [$step]])
            ->assertStatus(422)->assertJsonValidationErrors('options.resubmit_to');
    }
}

class RegUser extends User
{
    protected $table = 'test_users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;
}

class RegDoc extends Model
{
    protected $table = 'test_docs';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

class ContextProbeResolver implements ContextAwareApproverResolver
{
    public static ?ApprovalContext $seen = null;

    public function resolve(array $params, ?string $tenantId = null): array
    {
        return [];
    }

    public function resolveWithContext(array $params, ApprovalContext $context): array
    {
        self::$seen = $context;

        return array_map(fn ($u) => ['type' => 'user', 'id' => $u], $params['users'] ?? []);
    }
}

class NoTenantUser extends User
{
    protected $table = 'rb_users';

    protected $guarded = [];

    public $timestamps = false;
}

class RbacRole extends Model
{
    protected $table = 'rbac_roles';

    public $timestamps = false;

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(RbacPermission::class, 'rbac_role_permissions', 'roles_id', 'permissions_id');
    }
}

class RbacPermission extends Model
{
    protected $table = 'rbac_permissions';

    public $timestamps = false;
}

/** laravel-authentication shape: HasCustomRole, role() -> permissions(), hasPermissionTo(). */
class RbacUser extends User
{
    use HasCustomRole;

    protected $table = 'rbac_users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    public function role(): BelongsTo
    {
        return $this->belongsTo(RbacRole::class, 'roles_id');
    }

    public function hasPermissionTo(string $permission): bool
    {
        return (bool) $this->role?->permissions->contains('name', $permission);
    }
}

/** spatie/laravel-permission shape: a permission() query scope. */
class ScopedPermissionUser extends User
{
    protected $table = 'rbac_users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    public function scopePermission($query, $permissions)
    {
        return $query->whereIn('id', DB::table('rbac_user_grants')->whereIn('permission', (array) $permissions)->select('user_id'));
    }
}

/** Bumps the instance version right after the audit write, like a concurrent writer would. */
class VersionBumpingAuditService extends AuditService
{
    public function log(ApprovalInstance $instance, string $action, string $statusFrom, string $statusTo, ?string $taskId = null, ?string $comment = null, array $metadata = []): ApprovalLog
    {
        $log = parent::log($instance, $action, $statusFrom, $statusTo, $taskId, $comment, $metadata);
        ApprovalInstance::whereKey($instance->id)->increment('version');

        return $log;
    }
}

class RefsResolver implements ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return $params['refs'] ?? [];
    }
}

/** Same methods as RbacUser but not laravel-authentication's trait. */
class RoleLookalikeUser extends User
{
    protected $table = 'rbac_users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    public function role(): BelongsTo
    {
        return $this->belongsTo(RbacRole::class, 'roles_id');
    }

    public function hasPermissionTo(string $permission): bool
    {
        return false;
    }
}

class BrokenRoleUser extends RbacUser
{
    public function role(): BelongsTo
    {
        return $this->belongsTo(BrokenRole::class, 'roles_id');
    }
}

class BrokenRole extends RbacRole
{
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(RbacPermission::class, 'missing_role_permissions', 'roles_id', 'permissions_id');
    }
}
