<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Drivers\AuthIdentityResolver;
use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Admin routes with the shipped defaults: auth:api, permission per route,
 * tenant from laravel-support's TenantResolver (a foreign X-Tenant is refused).
 */
class SecureDefaultsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $defaults = require __DIR__.'/../../config/approval-flow.php';
        $app['config']->set('approval-flow.routes', $defaults['routes']);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
    }

    protected function workflow(string $tenant): ApprovalWorkflow
    {
        return ApprovalWorkflow::forceCreate([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenant,
            'slug' => "wf-{$tenant}",
            'name' => "wf-{$tenant}",
            'status' => 'active',
            'rejection_target' => 'draft',
        ]);
    }

    protected function loginTenantUser(string $tenant = 't1'): void
    {
        $this->actingAs(new GenericUser(['id' => 'u1', 'tenant_id' => $tenant]), 'api');
    }

    public function test_default_middleware_requires_auth(): void
    {
        $this->assertSame(['api', 'auth:api'], config('approval-flow.routes.admin_middleware'));
        $this->assertSame(['api', 'auth:api'], config('approval-flow.routes.middleware'));

        $this->getJson('/api/approval-admin/workflows')->assertStatus(401);
        $this->postJson('/api/approval/submit', [])->assertStatus(401);
    }

    public function test_admin_route_requires_permission(): void
    {
        $this->loginTenantUser();

        $h = ['X-Tenant' => 't1'];
        $this->getJson('/api/approval-admin/workflows', $h)->assertStatus(403);
        $this->postJson('/api/approval-admin/rules', [], $h)->assertStatus(403);
        $this->putJson('/api/approval-admin/settings', ['key' => 'mode', 'value' => 'none'], $h)->assertStatus(403);
        $this->postJson('/api/approval/submit', [], $h)->assertStatus(403);
    }

    public function test_x_tenant_header_cannot_switch_tenant(): void
    {
        $mine = $this->workflow('t1');
        $theirs = $this->workflow('t2');
        Gate::define('Approval.Workflows.View', fn () => true);
        Gate::define('Approval.Rules.Create', fn () => true);
        $this->loginTenantUser('t1');

        // 2.0: a header naming another tenant is refused (1.x ignored it), on both route groups.
        $this->getJson('/api/approval-admin/workflows', ['X-Tenant' => 't2'])->assertForbidden();
        $this->getJson("/api/approval-admin/workflows/{$theirs->id}", ['X-Tenant' => 't2'])->assertForbidden();
        $this->getJson('/api/approval/pending', ['X-Tenant' => 't2'])->assertForbidden();

        // Own tenant (header or none) works and stays tenant-scoped.
        $ids = collect($this->getJson('/api/approval-admin/workflows', ['X-Tenant' => 't1'])->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$mine->id], $ids->all());
        $this->getJson("/api/approval-admin/workflows/{$theirs->id}")->assertNotFound();

        $rule = ['module' => 'invoices', 'slug' => 'r', 'name' => 'r', 'condition_type' => 'action', 'conditions' => ['action' => 'create']];
        $this->postJson('/api/approval-admin/rules', $rule + ['workflow_id' => $theirs->id])->assertStatus(403);
        $this->postJson('/api/approval-admin/rules', $rule + ['workflow_id' => $mine->id])->assertStatus(201);
        $this->assertSame('t1', ApprovalRule::first()->tenant_id);
    }

    public function test_gate_elgibor_tenant_access_may_grant_another_tenant(): void
    {
        $theirs = $this->workflow('t2');
        Gate::define('Approval.Workflows.View', fn () => true);
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $tenant === 't2');
        $this->loginTenantUser('t1');

        $this->getJson("/api/approval-admin/workflows/{$theirs->id}", ['X-Tenant' => 't2'])->assertOk();
        $this->getJson('/api/approval-admin/workflows', ['X-Tenant' => 't3'])->assertForbidden();
    }

    public function test_x_tenant_is_never_read_on_host_routes(): void
    {
        Route::middleware('api')->get('host/tenant', fn () => ['tenant' => app(IdentityResolver::class)->getTenantId()]);
        $this->actingAs(new GenericUser(['id' => 'u1', 'tenant_id' => 't1']));

        $this->getJson('/host/tenant', ['X-Tenant' => 't2'])->assertOk()->assertExactJson(['tenant' => 't1']);
    }

    public function test_rule_activation_requires_permission_and_retires_previous_version(): void
    {
        $wf = $this->workflow('t1');
        $make = fn ($status) => ApprovalRule::create([
            'id' => Str::uuid()->toString(), 'tenant_id' => 't1', 'module' => 'invoices', 'slug' => 'r', 'name' => 'r',
            'condition_type' => 'action', 'conditions' => ['action' => 'create'], 'workflow_id' => $wf->id, 'status' => $status,
        ]);
        $old = $make('active');
        $draft = $make('draft');
        $this->loginTenantUser('t1');

        $this->postJson("/api/approval-admin/rules/{$draft->id}/activate")->assertStatus(403);

        Gate::define('Approval.Rules.Activate', fn () => true);
        $this->postJson("/api/approval-admin/rules/{$draft->id}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame('retired', $old->fresh()->status);
    }

    public function test_shipped_identity_resolver_works_with_auth_user(): void
    {
        $shipped = require __DIR__.'/../../config/approval-flow.php';
        $this->assertSame(AuthIdentityResolver::class, $shipped['identity_resolver']);

        $this->workflow('t1');
        Gate::define('Approval.Workflows.View', fn () => true);
        $this->loginTenantUser('t1');
        $this->getJson('/api/approval-admin/workflows')->assertOk();
    }

    public function test_permission_names_are_module_resource_action(): void
    {
        foreach (config('approval-flow.permissions') as $name) {
            $this->assertMatchesRegularExpression('/^Approval\.[A-Z][A-Za-z]+\.[A-Z][A-Za-z]+$/', $name);
        }
    }
}
