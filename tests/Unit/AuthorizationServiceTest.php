<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Exceptions\UnauthorizedActionException;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use ESolution\ApprovalFlow\Services\AuthorizationService;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Str;

class AuthorizationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Enable enforcement for these tests
        config(['approval-flow.enforce_service_auth' => true]);
    }

    // ──────────────────────────────────────────────────────
    // authorizeInstanceRead — tenant-level (default)
    // ──────────────────────────────────────────────────────

    public function test_tenant_level_read_allows_any_user_in_same_tenant(): void
    {
        config(['approval-flow.read_access_level' => 'tenant']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Bind an identity that is NOT the submitter but IS in the same tenant
        $this->bindIdentity('user', 'random-user-999', 'tenant-1');

        $service = app(AuthorizationService::class);
        $service->authorizeInstanceRead($instance->id);

        // No exception = passed
        $this->assertTrue(true);
    }

    public function test_tenant_level_read_blocks_cross_tenant(): void
    {
        config(['approval-flow.read_access_level' => 'tenant']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        $this->bindIdentity('user', 'user-in-other-tenant', 'tenant-2');

        $service = app(AuthorizationService::class);

        $this->expectException(UnauthorizedActionException::class);
        $service->authorizeInstanceRead($instance->id);
    }

    // ──────────────────────────────────────────────────────
    // authorizeInstanceRead — actor-level
    // ──────────────────────────────────────────────────────

    public function test_actor_level_read_allows_submitter(): void
    {
        config(['approval-flow.read_access_level' => 'actor']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        $this->bindIdentity('user', 'submitter-1', 'tenant-1');

        $service = app(AuthorizationService::class);
        $service->authorizeInstanceRead($instance->id);

        $this->assertTrue(true);
    }

    public function test_actor_level_read_allows_approver_with_task(): void
    {
        config(['approval-flow.read_access_level' => 'actor']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Create a task for the approver
        ApprovalTask::forceCreate([
            'id' => Str::uuid()->toString(),
            'tenant_id' => 'tenant-1',
            'instance_id' => $instance->id,
            'step_id' => Str::uuid()->toString(),
            'assignee_type' => 'user',
            'assignee_id' => 'approver-1',
            'state' => 'pending',
        ]);

        $this->bindIdentity('user', 'approver-1', 'tenant-1');

        $service = app(AuthorizationService::class);
        $service->authorizeInstanceRead($instance->id);

        $this->assertTrue(true);
    }

    public function test_actor_level_read_allows_past_approver(): void
    {
        config(['approval-flow.read_access_level' => 'actor']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Create a task that's already been acted on
        ApprovalTask::forceCreate([
            'id' => Str::uuid()->toString(),
            'tenant_id' => 'tenant-1',
            'instance_id' => $instance->id,
            'step_id' => Str::uuid()->toString(),
            'assignee_type' => 'user',
            'assignee_id' => 'past-approver',
            'state' => 'approved',
            'acted_at' => now(),
        ]);

        $this->bindIdentity('user', 'past-approver', 'tenant-1');

        $service = app(AuthorizationService::class);
        $service->authorizeInstanceRead($instance->id);

        $this->assertTrue(true);
    }

    public function test_actor_level_read_blocks_unrelated_user_in_same_tenant(): void
    {
        config(['approval-flow.read_access_level' => 'actor']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Bind an identity that is NOT the submitter and has NO tasks
        $this->bindIdentity('user', 'unrelated-user', 'tenant-1');

        $service = app(AuthorizationService::class);

        $this->expectException(UnauthorizedActionException::class);
        $this->expectExceptionMessage('You are not authorized to read this approval instance.');
        $service->authorizeInstanceRead($instance->id);
    }

    public function test_actor_level_read_allows_admin_actor_type(): void
    {
        config([
            'approval-flow.read_access_level' => 'actor',
            'approval-flow.read_access_admin_types' => ['admin', 'superadmin'],
        ]);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Bind an admin actor type
        $this->bindIdentity('admin', 'admin-user-1', 'tenant-1');

        $service = app(AuthorizationService::class);
        $service->authorizeInstanceRead($instance->id);

        $this->assertTrue(true);
    }

    public function test_actor_level_read_still_enforces_tenant_boundary(): void
    {
        config(['approval-flow.read_access_level' => 'actor']);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Even though this is the submitter actor, they're in a different tenant
        $this->bindIdentity('user', 'submitter-1', 'tenant-2');

        $service = app(AuthorizationService::class);

        $this->expectException(UnauthorizedActionException::class);
        $service->authorizeInstanceRead($instance->id);
    }

    public function test_enforcement_disabled_skips_all_checks(): void
    {
        config([
            'approval-flow.enforce_service_auth' => false,
            'approval-flow.read_access_level' => 'actor',
        ]);

        $instance = $this->createInstance(tenantId: 'tenant-1', submitterType: 'user', submitterId: 'submitter-1');

        // Bind an unrelated identity in a different tenant
        $this->bindIdentity('user', 'nobody', 'tenant-999');

        $service = app(AuthorizationService::class);
        $service->authorizeInstanceRead($instance->id);

        $this->assertTrue(true);
    }

    // ──────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────

    protected function createInstance(
        string $tenantId,
        string $submitterType,
        string $submitterId,
    ): ApprovalInstance {
        return ApprovalInstance::forceCreate([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => Str::uuid()->toString(),
            'workflow_id' => $this->createWorkflowId($tenantId),
            'state' => 'pending',
            'submitted_by_type' => $submitterType,
            'submitted_by_id' => $submitterId,
            'version' => 1,
        ]);
    }

    protected function bindIdentity(string $actorType, string $actorId, ?string $tenantId): void
    {
        $this->app->singleton(IdentityResolver::class, fn () => new class($actorType, $actorId, $tenantId) implements IdentityResolver
        {
            public function __construct(
                private readonly string $actorType,
                private readonly string $actorId,
                private readonly ?string $tenantId,
            ) {}

            public function getActorType(): string
            {
                return $this->actorType;
            }

            public function getActorId(): string
            {
                return $this->actorId;
            }

            public function getTenantId(): ?string
            {
                return $this->tenantId;
            }
        });
    }
}
