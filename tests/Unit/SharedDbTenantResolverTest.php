<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ESolution\ApprovalFlow\Drivers\SharedDbTenantResolver;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class SharedDbTenantResolverTest extends TestCase
{
    protected SharedDbTenantResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new SharedDbTenantResolver;
    }

    // ──────────────────────────────────────────────────────
    // Path A: Authenticated user WITH tenant_id
    // ──────────────────────────────────────────────────────

    public function test_returns_user_tenant_id_when_authenticated_user_has_tenant_id(): void
    {
        $user = new UserWithTenant;
        $user->tenant_id = 'tenant-abc';
        Auth::shouldReceive('user')->andReturn($user);

        $this->assertEquals('tenant-abc', $this->resolver->getTenantId());
    }

    public function test_returns_user_tenant_id_when_header_matches(): void
    {
        $user = new UserWithTenant;
        $user->tenant_id = 'tenant-abc';
        Auth::shouldReceive('user')->andReturn($user);

        $this->app['request']->headers->set('X-Tenant', 'tenant-abc');

        $this->assertEquals('tenant-abc', $this->resolver->getTenantId());
    }

    public function test_returns_user_tenant_id_even_when_header_mismatches(): void
    {
        $user = new UserWithTenant;
        $user->tenant_id = 'tenant-abc';
        Auth::shouldReceive('user')->andReturn($user);

        $this->app['request']->headers->set('X-Tenant', 'tenant-EVIL');

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn ($msg) => str_contains($msg, 'X-Tenant header mismatch'));

        // Must return user's actual tenant, NOT the spoofed header
        $this->assertEquals('tenant-abc', $this->resolver->getTenantId());
    }

    // ──────────────────────────────────────────────────────
    // Path B: Authenticated user WITHOUT tenant_id
    // ──────────────────────────────────────────────────────

    public function test_authenticated_user_without_tenant_id_ignores_x_tenant_header(): void
    {
        $user = new UserWithoutTenant;
        Auth::shouldReceive('user')->andReturn($user);

        $this->app['request']->headers->set('X-Tenant', 'tenant-EVIL');

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn ($msg) => str_contains($msg, 'X-Tenant header ignored for authenticated user without tenant_id'));

        // Must return null — NOT the header value
        $this->assertNull($this->resolver->getTenantId());
    }

    public function test_authenticated_user_without_tenant_id_returns_null_without_header(): void
    {
        $user = new UserWithoutTenant;
        Auth::shouldReceive('user')->andReturn($user);

        $this->assertNull($this->resolver->getTenantId());
    }

    // ──────────────────────────────────────────────────────
    // Path C: No authenticated user (service-to-service)
    // ──────────────────────────────────────────────────────

    public function test_unauthenticated_request_trusts_x_tenant_header(): void
    {
        config(['approval-flow.trust_tenant_header_without_user' => true]);
        Auth::shouldReceive('user')->andReturn(null);

        $this->app['request']->headers->set('X-Tenant', 'service-tenant-123');

        $this->assertEquals('service-tenant-123', $this->resolver->getTenantId());
    }

    public function test_unauthenticated_request_ignores_x_tenant_header_by_default(): void
    {
        Auth::shouldReceive('user')->andReturn(null);

        $this->app['request']->headers->set('X-Tenant', 'service-tenant-123');

        $this->assertNull($this->resolver->getTenantId());
    }

    public function test_tenant_attribute_is_configurable(): void
    {
        config(['approval-flow.tenant_attribute' => 'organization_id']);
        $user = new class extends User
        {
            protected $guarded = [];
        };
        $user->forceFill(['id' => 7, 'organization_id' => 'org-1']);
        Auth::shouldReceive('user')->andReturn($user);

        $this->assertSame('org-1', $this->resolver->getTenantId());
    }

    public function test_unauthenticated_request_without_header_returns_null(): void
    {
        Auth::shouldReceive('user')->andReturn(null);

        $this->assertNull($this->resolver->getTenantId());
    }

    // ──────────────────────────────────────────────────────
    // Actor resolution
    // ──────────────────────────────────────────────────────

    public function test_get_actor_type_returns_user(): void
    {
        $this->assertEquals('user', $this->resolver->getActorType());
    }

    public function test_get_actor_id_returns_system_when_unauthenticated(): void
    {
        Auth::shouldReceive('user')->andReturn(null);

        $this->assertEquals('system', $this->resolver->getActorId());
    }

    public function test_get_actor_id_returns_user_id_when_authenticated(): void
    {
        $user = new UserWithTenant;
        $user->id = 42;
        Auth::shouldReceive('user')->andReturn($user);

        $this->assertEquals('42', $this->resolver->getActorId());
    }
}

/**
 * Stub user model WITH tenant_id attribute.
 */
class UserWithTenant extends Authenticatable
{
    public string $tenant_id = '';

    public int $id = 1;

    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }
}

/**
 * Stub user model WITHOUT tenant_id attribute.
 * Simulates a user model that doesn't use multi-tenancy columns.
 */
class UserWithoutTenant extends Authenticatable
{
    public int $id = 99;

    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }
}
