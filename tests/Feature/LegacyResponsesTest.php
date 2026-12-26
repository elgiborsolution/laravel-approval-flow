<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;

/**
 * Golden responses of every endpoint, recorded from 1.2.2 (before the envelope existed).
 * With the envelope off the package must answer byte-identically (status + raw body).
 * Re-record only on purpose: RECORD_LEGACY=1 vendor/bin/phpunit --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    public const FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
        });
        Carbon::setTestNow('2026-12-01 10:00:00');

        config([
            'auth.providers.users.model' => GoldenUser::class,
            'approval-flow.approvable_types' => ['invoice' => GoldenInvoice::class],
            'approval-flow.approver_resolvers' => ['golden' => GoldenApproverResolver::class],
        ]);
        Gate::before(fn (?Authenticatable $u = null) => true);
    }

    /** Shipped security defaults, except the guard (tests authenticate with actingAs). */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set([
            'approval-flow.routes.require_identity' => true,
            'approval-flow.routes.api_require_tenant' => true,
            'approval-flow.routes.admin_require_tenant' => true,
            'approval-flow.enforce_service_auth' => true,
            'approval-flow.read_access_level' => 'actor',
        ]);
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            $this->assertSame($response, $actual[$case], "legacy response changed: {$case}");
        }
    }

    /**
     * Calls every endpoint (success and error shapes) in a fixed order with fixed ids and clock.
     *
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };

        GoldenUser::create(['id' => 'approver', 'tenant_id' => 't1', 'password' => bcrypt('secret')]);
        GoldenUser::create(['id' => 'delegate', 'tenant_id' => 't1']);
        GoldenUser::create(['id' => 'no-tenant']);
        $workflowId = $this->goldenWorkflow('t1');
        $otherTenantWorkflow = $this->goldenWorkflow('t2', 'other');
        $invoice = fn () => GoldenInvoice::create(['id' => Str::uuid()->toString(), 'tenant_id' => 't1'])->id;
        $submit = fn () => $this->postJson('/api/approval/submit', ['module' => 'invoices', 'approvable_type' => 'invoice', 'approvable_id' => $invoice()]);

        // Middleware errors
        $rec('unauthenticated_401', $this->getJson('/api/approval/pending'));
        $this->actingAs(GoldenUser::find('no-tenant'));
        $rec('tenant_required_403', $this->getJson('/api/approval/pending'));
        $rec('admin_tenant_required_403', $this->getJson('/api/approval-admin/settings'));

        // Requester (submits; must not approve own request)
        $this->actingAs(new GoldenUser(['id' => 'requester', 'tenant_id' => 't1']));
        $rec('check_200', $this->postJson('/api/approval/check', ['module' => 'invoices', 'action' => 'create']));
        $rec('check_422', $this->postJson('/api/approval/check', []));
        $first = $rec('submit_201', $submit())->json('data.id');
        $rec('submit_422_unregistered', $this->postJson('/api/approval/submit', ['module' => 'invoices', 'approvable_type' => 'nope', 'approvable_id' => 'x']));
        $rec('submit_404', $this->postJson('/api/approval/submit', ['module' => 'invoices', 'approvable_type' => 'invoice', 'approvable_id' => 'missing']));
        $rec('submit_422_validation', $this->postJson('/api/approval/submit', ['module' => 'invoices']));
        $second = $submit()->json('data.id');
        $third = $submit()->json('data.id');
        $fourth = $submit()->json('data.id');
        $rec('status_200', $this->getJson("/api/approval/{$first}/status"));
        $rec('history_200', $this->getJson("/api/approval/{$first}/history"));

        // Approver
        $this->actingAs(GoldenUser::find('approver'));
        $rec('pending_200', $this->getJson('/api/approval/pending'));
        $task = fn (string $instance) => \ESolution\ApprovalFlow\Models\ApprovalTask::where('instance_id', $instance)->where('state', 'pending')->value('id');
        $rec('approve_422_task_mismatch', $this->postJson("/api/approval/{$second}/approve", ['task_id' => $task($first)]));
        $rec('approve_422_validation', $this->postJson("/api/approval/{$first}/approve", []));
        $rec('approve_200', $this->postJson("/api/approval/{$first}/approve", ['task_id' => $task($first), 'comment' => 'ok']));
        $rec('reject_200', $this->postJson("/api/approval/{$second}/reject", ['task_id' => $task($second), 'comment' => 'no']));
        $rec('delegate_422_unknown', $this->postJson("/api/approval/{$third}/delegate", ['task_id' => $task($third), 'delegate_type' => 'user', 'delegate_id' => 'ghost']));
        $rec('delegate_200', $this->postJson("/api/approval/{$third}/delegate", ['task_id' => $task($third), 'delegate_type' => 'user', 'delegate_id' => 'delegate']));
        $rec('challenge_200', $challenge = $this->postJson("/api/approval/{$fourth}/instant/challenge"));
        $rec('verify_200', $this->postJson("/api/approval/{$fourth}/instant/verify", ['challenge_id' => $challenge->json('data.challenge_id'), 'response' => 'secret']));
        $rec('status_403_foreign', $this->actingAs(new GoldenUser(['id' => 'stranger', 'tenant_id' => 't1']))->getJson("/api/approval/{$third}/status"));

        $this->actingAs(new GoldenUser(['id' => 'requester', 'tenant_id' => 't1']));
        $rec('cancel_200', $this->postJson("/api/approval/{$third}/cancel", ['comment' => 'not needed']));

        // Admin
        $this->actingAs(GoldenUser::find('approver'));
        $rec('settings_get_200', $this->getJson('/api/approval-admin/settings'));
        $rec('settings_put_200', $this->putJson('/api/approval-admin/settings', ['key' => 'mode', 'value' => 'regular']));
        $rec('settings_put_422', $this->putJson('/api/approval-admin/settings', []));
        $rec('workflows_list_200', $this->getJson('/api/approval-admin/workflows'));
        $draft = $rec('workflow_create_201', $this->postJson('/api/approval-admin/workflows', [
            'slug' => 'po', 'name' => 'PO', 'steps' => [['name' => 'Manager', 'resolver_key' => 'golden']],
        ]))->json('data.id');
        $rec('workflow_show_200', $this->getJson("/api/approval-admin/workflows/{$draft}"));
        $rec('workflow_show_404', $this->getJson("/api/approval-admin/workflows/{$otherTenantWorkflow}"));
        $rec('workflow_publish_200', $this->postJson("/api/approval-admin/workflows/{$draft}/publish"));
        $rec('workflow_publish_422', $this->postJson("/api/approval-admin/workflows/{$draft}/publish"));
        $rule = ['module' => 'invoices', 'slug' => 'big', 'name' => 'Big', 'condition_type' => 'action', 'conditions' => ['create']];
        $rec('rule_create_403_foreign_workflow', $this->postJson('/api/approval-admin/rules', $rule + ['workflow_id' => $otherTenantWorkflow]));
        $ruleId = $rec('rule_create_201', $this->postJson('/api/approval-admin/rules', $rule + ['workflow_id' => $draft]))->json('data.id');
        $rec('rules_list_200', $this->getJson('/api/approval-admin/rules'));
        $rec('rule_activate_200', $this->postJson("/api/approval-admin/rules/{$ruleId}/activate"));
        $rec('rule_activate_422', $this->postJson("/api/approval-admin/rules/{$ruleId}/activate"));
        $rec('metrics_200', $this->getJson('/api/approval-admin/metrics'));
        $rec('audit_verify_200', $this->getJson("/api/approval-admin/audit/verify?instance_id={$first}"));
        $rec('audit_verify_422', $this->getJson('/api/approval-admin/audit/verify'));
        $rec('checkpoints_200', $this->getJson('/api/approval-admin/audit/checkpoints'));
        unset($workflowId);

        return $out;
    }

    protected function goldenWorkflow(string $tenant, string $slug = 'golden'): string
    {
        $workflow = ApprovalWorkflow::forceCreate([
            'id' => Str::uuid()->toString(), 'tenant_id' => $tenant, 'slug' => $slug, 'name' => 'Golden',
            'status' => 'active', 'rejection_target' => 'draft',
        ]);
        ApprovalWorkflowStep::forceCreate([
            'id' => Str::uuid()->toString(), 'workflow_id' => $workflow->id, 'order' => 1, 'name' => 'Approve',
            'resolver_key' => 'golden', 'approval_type' => 'any',
        ]);

        return $workflow->id;
    }
}

class GoldenUser extends User
{
    protected $table = 'test_users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;
}

class GoldenInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'test_invoices';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

class GoldenApproverResolver implements \ESolution\ApprovalFlow\Contracts\ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return [['type' => 'user', 'id' => 'approver']];
    }
}
