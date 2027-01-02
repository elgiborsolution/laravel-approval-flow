<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Contracts\ApproverResolver;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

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
            // The fixture is the 1.x contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestIncomplete('Recorded '.self::FIXTURE.'; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        // Laravel 13.50+ renders a missing model as "Not Found": framework output, same for the legacy release.
        $framework = fn (array $r) => ['body' => preg_replace('/"No query results for model [^"]*"/', '"Not Found"', $r['body'])] + $r;
        foreach ($expected as $case => $response) {
            $this->assertSame($framework($response), $framework($actual[$case]), "legacy response changed: {$case}");
        }
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (old success body -> data, paginator -> data + meta, error -> message).
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        foreach ($this->scenario() as $case => $response) {
            $this->assertSame($legacy[$case]['status'], $response['status'], "status unchanged: {$case}");
            $this->assertSame(self::envelopeOf($case, $legacy[$case]), json_decode($response['body'], true), "envelope: {$case}");
        }
    }

    /** @param  array{status: int, body: string}  $legacy */
    private static function envelopeOf(string $case, array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $reason = Response::$statusTexts[$status];

        if ($status < 300) {
            return match (true) {
                isset($old['current_page'], $old['total']) => ['status' => 200, 'message' => 'OK', 'data' => $old['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['current_page'], 'per_page' => $old['per_page'], 'total' => $old['total'], 'last_page' => $old['last_page']]],
                array_keys($old) === ['data'] => ['status' => $status, 'message' => $reason, 'data' => $old['data'], 'errors' => null],
                // A bare confirmation message stays the message (settings update).
                array_keys($old) === ['message'] => ['status' => $status, 'message' => $old['message'], 'data' => null, 'errors' => null],
            };
        }

        $message = match (true) {
            $status === 401 => 'Unauthenticated.', // AuthenticationException, rendered by laravel-support
            $status === 404 && ! isset($old['error']) && str_starts_with($old['message'], 'No query results') => 'Not found.', // never names the model
            default => $old['message'] ?? $old['error'] ?? $reason,
        };

        return ['status' => $status, 'message' => $message, 'data' => null, 'errors' => $old['errors'] ?? null];
    }

    public function test_off_mode_acting_twice_is_a_409_with_a_code(): void
    {
        config(['app.debug' => false]);
        // 2.1: was a 500 (RuntimeException) in 1.x/2.0.
        $this->approveTwice()->assertStatus(409)->assertJsonPath('error', 'APPROVAL_TASK_NOT_ACTIONABLE');
    }

    public function test_on_mode_acting_twice_is_a_409_and_host_routes_keep_their_body(): void
    {
        config(['elgibor.responses.envelope' => true, 'app.debug' => false]);

        // Acting twice: 409 with a code (2.1; was a 500 in 2.0).
        $this->approveTwice()->assertStatus(409)->assertJsonPath('code', 'APPROVAL_TASK_NOT_ACTIONABLE')->assertJsonPath('data', null);

        // UnauthorizedActionException thrown from app code on a host route keeps its legacy body.
        Route::middleware('api')->get('host/deny', fn () => throw new UnauthorizedActionException('no'));
        $this->getJson('/host/deny')->assertStatus(403)->assertExactJson(['error' => 'Unauthorized', 'message' => 'no']);
    }

    private function approveTwice(): TestResponse
    {
        GoldenUser::create(['id' => 'approver', 'tenant_id' => 't1']);
        $this->goldenWorkflow('t1');
        $this->actingAs(new GoldenUser(['id' => 'requester', 'tenant_id' => 't1']));
        $id = $this->postJson('/api/approval/submit', ['module' => 'invoices', 'approvable_type' => 'invoice',
            'approvable_id' => GoldenInvoice::create(['id' => 'inv-1', 'tenant_id' => 't1'])->id])->json('data.id');
        $this->actingAs(GoldenUser::find('approver'));
        $task = ApprovalTask::where('instance_id', $id)->value('id');
        $this->postJson("/api/approval/{$id}/approve", ['task_id' => $task])->assertOk();

        return $this->postJson("/api/approval/{$id}/approve", ['task_id' => $task]);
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
        $task = fn (string $instance) => ApprovalTask::where('instance_id', $instance)->where('state', 'pending')->value('id');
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

class GoldenInvoice extends Model
{
    protected $table = 'test_invoices';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

class GoldenApproverResolver implements ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return [['type' => 'user', 'id' => 'approver']];
    }
}
