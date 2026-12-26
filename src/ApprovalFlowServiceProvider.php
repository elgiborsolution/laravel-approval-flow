<?php

namespace ESolution\ApprovalFlow;

use ElgiborSolution\Support\Config\LegacyConfig;
use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;
use ESolution\ApprovalFlow\Contracts\AuditAnchor;
use ESolution\ApprovalFlow\Contracts\AuthVerifier;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Drivers\NullIdentityResolver;
use Illuminate\Support\ServiceProvider;

class ApprovalFlowServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/approval-flow.php', 'approval-flow');
        // Stale config only warns in our own install command (any other *:install throws).
        LegacyConfig::installCommand('approval-flow', 'approval:install');

        $this->registerBindings();
        $this->registerServices();
    }

    public function boot(): void
    {
        // Removed in 2.0 (UPGRADE.md): customized values fail loudly (HTTP + queue), console only warns.
        LegacyConfig::assertAbsent('e-solution/laravel-approval-flow', 'approval-flow', [
            'routes.api_middleware' => ['renamed to routes.middleware', ['api', 'auth:api']],
            'tenant_attribute' => ['set ELGIBOR_TENANT_USER_ATTRIBUTE (config elgibor.tenancy.user_attribute) instead', 'tenant_id'],
            'trust_tenant_header_without_user' => ['removed; your service-auth middleware sets the request attribute elgibor.trusted_tenant instead', false],
            'tenant_resolver' => ['removed (unused TenantConnectionResolver); delete the key', 'ESolution\\ApprovalFlow\\Drivers\\SharedDbTenantResolver'],
        ]);

        $this->publishConfig();
        $this->loadMigrations();
        $this->loadRoutes();
        $this->validateSentinels();
        $this->registerCommands();
    }

    protected function registerBindings(): void
    {
        // State driver
        $this->app->singleton(ApprovableStateDriver::class, function ($app) {
            return $app->make(config('approval-flow.state_driver'));
        });

        // Identity resolver (default: no-op)
        $this->app->singleton(IdentityResolver::class, function ($app) {
            $resolver = config('approval-flow.identity_resolver');

            return $resolver
                ? $app->make($resolver)
                : $app->make(NullIdentityResolver::class);
        });

        // Auth verifier (instant approval)
        $this->app->singleton(AuthVerifier::class, function ($app) {
            return $app->make(config('approval-flow.auth_verifier'));
        });

        // Audit anchor
        $this->app->singleton(AuditAnchor::class, function ($app) {
            return $app->make(config('approval-flow.audit_anchor'));
        });

        // Initialize bypass flags as false
        $this->app->instance('approval.retention_active', false);
        $this->app->instance('approval.anchoring_active', false);
    }

    protected function registerServices(): void
    {
        $this->app->singleton(Services\ConfigResolver::class);
        $this->app->singleton(Services\RuleEngine::class);
        $this->app->singleton(Services\AuditService::class);
        $this->app->singleton(Services\AuthorizationService::class);
        $this->app->singleton(Services\WorkflowEngine::class);
        $this->app->singleton(Services\DelegationService::class);
        $this->app->singleton(Services\InstantApprovalService::class);
        $this->app->singleton(Services\SlaService::class);
        $this->app->singleton(Services\OutboxProcessor::class);
        $this->app->singleton(Services\RetentionService::class);
        $this->app->singleton(Services\MetricsService::class);
    }

    protected function publishConfig(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/approval-flow.php' => config_path('approval-flow.php'),
            ], 'approval-flow-config');

            $this->publishes([
                __DIR__.'/../database/migrations/' => database_path('migrations'),
            ], 'approval-flow-migrations');
        }
    }

    protected function loadMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function loadRoutes(): void
    {
        if (config('approval-flow.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        }
    }

    protected function validateSentinels(): void
    {
        $sentinelTenant = config('approval-flow.sentinel_tenant', '__SYSTEM__');
        $sentinelModule = config('approval-flow.sentinel_module', '__GLOBAL__');

        $pattern = '/^__[A-Z_]+__$/';

        if (! preg_match($pattern, $sentinelTenant)) {
            throw new \InvalidArgumentException(
                "approval-flow.sentinel_tenant must match {$pattern}. Got: {$sentinelTenant}"
            );
        }

        if (! preg_match($pattern, $sentinelModule)) {
            throw new \InvalidArgumentException(
                "approval-flow.sentinel_module must match {$pattern}. Got: {$sentinelModule}"
            );
        }
    }

    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                Commands\ProcessOutboxCommand::class,
                Commands\CheckSlaCommand::class,
                Commands\PurgeRetainedCommand::class,
                Commands\MetricsSnapshotCommand::class,
                Commands\AnchorAuditCommand::class,
                Commands\InstallCommand::class,
            ]);
        }
    }
}
