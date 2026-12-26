<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ElgiborSolution\Support\Tenancy\DefaultTenantResolver;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\ApprovalFlow\Drivers\AuthIdentityResolver;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Auth\GenericUser;

/**
 * The tenant rules themselves are pinned by laravel-support; here: the resolver delegates to
 * TenantResolver::current() (per call, so runAs() is honored) and the actor is the auth user.
 * HTTP behaviour (header refused / gate / host routes) is in Feature\SecureDefaultsTest.
 */
class AuthIdentityResolverTest extends TestCase
{
    protected AuthIdentityResolver $resolver;

    /** As on an HTTP request: the request's user resolver returns the user. */
    private function login(GenericUser $user): void
    {
        $this->actingAs($user);
        $this->app['request']->setUserResolver(fn () => $user);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new AuthIdentityResolver;
    }

    public function test_tenant_is_the_users_attribute(): void
    {
        $this->login(new GenericUser(['id' => 1, 'tenant_id' => 'tenant-abc']));

        $this->assertSame('tenant-abc', $this->resolver->getTenantId());
    }

    public function test_user_attribute_comes_from_elgibor_tenancy(): void
    {
        config(['elgibor.tenancy.user_attribute' => 'organization_id']);
        $this->login(new GenericUser(['id' => 7, 'organization_id' => 'org-1', 'tenant_id' => 'ignored']));

        $this->assertSame('org-1', $this->resolver->getTenantId());
    }

    public function test_user_without_tenant_and_no_user_are_system_level(): void
    {
        $this->assertNull($this->resolver->getTenantId());

        $this->login(new GenericUser(['id' => 1]));
        $this->assertNull($this->resolver->getTenantId());
    }

    public function test_header_outside_package_routes_is_never_read(): void
    {
        $this->app['request']->headers->set('X-Tenant', 'tenant-EVIL');
        $this->assertNull($this->resolver->getTenantId());

        $this->login(new GenericUser(['id' => 1, 'tenant_id' => 'tenant-abc']));
        $this->assertSame('tenant-abc', $this->resolver->getTenantId());
    }

    public function test_trusted_request_attribute_names_the_tenant_without_a_user(): void
    {
        $this->app['request']->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, 'service-tenant');

        $this->assertSame('service-tenant', $this->resolver->getTenantId());
    }

    public function test_run_as_wins_and_is_restored(): void
    {
        $this->login(new GenericUser(['id' => 1, 'tenant_id' => 'tenant-abc']));

        $inside = app(TenantResolver::class)->runAs('job-tenant', fn () => $this->resolver->getTenantId());

        $this->assertSame('job-tenant', $inside);
        $this->assertSame('tenant-abc', $this->resolver->getTenantId());
    }

    public function test_auth_guard_user_alone_is_not_a_tenant(): void
    {
        // Workers keep the guard's user across jobs; background work names its tenant with runAs().
        $this->actingAs(new GenericUser(['id' => 1, 'tenant_id' => 'tenant-abc']));

        $this->assertNull($this->resolver->getTenantId());
    }

    public function test_actor_is_the_authenticated_user(): void
    {
        $this->assertSame('user', $this->resolver->getActorType());
        $this->assertSame('system', $this->resolver->getActorId());

        $this->actingAs(new GenericUser(['id' => 42]));
        $this->assertSame('42', $this->resolver->getActorId());
    }
}
