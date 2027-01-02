<?php

namespace ESolution\ApprovalFlow\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\ApprovalFlow\ApprovalFlowServiceProvider;
use ESolution\ApprovalFlow\Drivers\AuthIdentityResolver;
use ESolution\ApprovalFlow\Drivers\EloquentStateDriver;
use ESolution\ApprovalFlow\Drivers\NullAuditAnchor;
use ESolution\ApprovalFlow\Drivers\PasswordReauthVerifier;
use ESolution\ApprovalFlow\Drivers\RoleBasedApproverResolver;
use ESolution\ApprovalFlow\Models\ApprovalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [
            SupportServiceProvider::class,
            ApprovalFlowServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        // Use SQLite in-memory for fast test execution
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => env('TEST_DB_PREFIX', ''), // CI sets one so raw SQL must honour the connection prefix
        ]);

        // Optional real-DB run: TEST_DB_DRIVER=pgsql|mysql plus DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD
        if ($driver = env('TEST_DB_DRIVER')) {
            $app['config']->set('database.connections.testing', array_merge(
                $app['config']->get("database.connections.{$driver}"),
                ['host' => env('DB_HOST'), 'port' => env('DB_PORT'), 'database' => env('DB_DATABASE'),
                    'username' => env('DB_USERNAME'), 'password' => env('DB_PASSWORD'),
                    'prefix' => env('TEST_DB_PREFIX', '')]
            ));
        }

        // Set package config defaults
        $app['config']->set('approval-flow.table_prefix', 'approval_');
        $app['config']->set('approval-flow.sentinel_tenant', '__SYSTEM__');
        $app['config']->set('approval-flow.sentinel_module', '__GLOBAL__');
        $app['config']->set('approval-flow.audit_hash_algo', 'sha256');
        $app['config']->set('approval-flow.default_status_field', 'status_txt');
        $app['config']->set('approval-flow.outbox.enabled', true);
        $app['config']->set('approval-flow.outbox.max_attempts', 3);
        $app['config']->set('approval-flow.outbox.lease_seconds', 300);
        $app['config']->set('approval-flow.outbox.retry_delay_seconds', 60);
        $app['config']->set('approval-flow.routes.enabled', true);
        // Legacy controller tests run without a guard; SecureDefaultsTest covers the real defaults.
        $app['config']->set('approval-flow.routes.middleware', ['api']);
        $app['config']->set('approval-flow.routes.admin_middleware', ['api']);
        $app['config']->set('approval-flow.routes.admin_require_tenant', false);
        $app['config']->set('approval-flow.routes.api_require_tenant', false);
        $app['config']->set('approval-flow.routes.require_identity', false);
        $app['config']->set('approval-flow.enforce_service_auth', false);
        $app['config']->set('approval-flow.read_access_level', 'tenant');
        $app['config']->set('approval-flow.challenge_ttl_seconds', 300);
        $app['config']->set('approval-flow.challenge_max_attempts', 3);

        // Use default drivers
        $app['config']->set('approval-flow.state_driver', EloquentStateDriver::class);
        $app['config']->set('approval-flow.audit_anchor', NullAuditAnchor::class);
        $app['config']->set('approval-flow.auth_verifier', PasswordReauthVerifier::class);
        $app['config']->set('approval-flow.identity_resolver', AuthIdentityResolver::class);
        $app['config']->set('approval-flow.approver_resolvers', [
            'role' => RoleBasedApproverResolver::class,
        ]);
    }

    /**
     * Define database migrations. SQLite won't run triggers/generated columns,
     * so we skip DB-specific features and test logic only.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
    }

    /** A real workflow row, for fixtures that need a valid workflow_id FK. */
    protected function createWorkflowId(?string $tenantId = null): string
    {
        return ApprovalWorkflow::forceCreate([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $tenantId,
            'slug' => 'fixture-'.Str::random(8),
            'name' => 'Fixture',
            'status' => 'active',
            'rejection_target' => 'draft',
        ])->id;
    }
}
