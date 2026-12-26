<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\ApprovalFlow\ApprovalFlowServiceProvider;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 2.0 breaks: removed keys fail loudly, route config shape, install command. */
class UpgradeTest extends TestCase
{
    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new ApprovalFlowServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    public function test_untouched_old_values_are_inert(): void
    {
        config([
            'approval-flow.routes.api_middleware' => ['api', 'auth:api'],
            'approval-flow.tenant_attribute' => 'tenant_id',
            'approval-flow.trust_tenant_header_without_user' => false,
            'approval-flow.tenant_resolver' => 'ESolution\\ApprovalFlow\\Drivers\\SharedDbTenantResolver',
        ]);

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'approval-flow.routes.api_middleware' => ['api', 'auth:sanctum'],
            'approval-flow.tenant_attribute' => 'organization_id',
            'approval-flow.trust_tenant_header_without_user' => true,
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('approval-flow.routes.api_middleware: renamed to routes.middleware', $e->getMessage());
            $this->assertStringContainsString('approval-flow.tenant_attribute', $e->getMessage());
            $this->assertStringContainsString('approval-flow.trust_tenant_header_without_user', $e->getMessage());
        }

        foreach (['approval:check-sla', 'approval:process-outbox', 'queue:work', 'route:cache', 'passport:install', 'other:install'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'approval:install');
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_old_published_routes_block_without_prefix_fails_route_cache(): void
    {
        // route:cache must not write a route table without the package routes (silent 404s in production).
        config(['approval-flow.routes' => ['enabled' => true, 'admin_middleware' => ['api']]]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: true, command: 'route:cache');
    }

    public function test_old_published_routes_block_without_prefix_registers_nothing_in_maintenance_commands(): void
    {
        // A 1.x published config replaces the whole `routes` array (no prefix keys).
        config(['approval-flow.routes' => ['enabled' => true, 'api_middleware' => ['api'], 'admin_middleware' => ['api']]]);
        Log::spy();
        $before = count(Route::getRoutes());

        $this->bootProviderAgain(console: true);

        $this->assertSame($before, count(Route::getRoutes()));
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_prefixes_and_disabling_come_from_config(): void
    {
        config(['approval-flow.routes.prefix' => 'x/approvals', 'approval-flow.routes.admin_prefix' => '/x/approvals-admin/']);
        $this->bootProviderAgain(console: true);
        Route::getRoutes()->refreshNameLookups();
        $uris = collect(Route::getRoutes()->getRoutes())->map->uri();

        $this->assertContains('x/approvals/check', $uris);
        $this->assertContains('x/approvals-admin/settings', $uris);
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('approval-flow.php');
        File::delete($target);

        try {
            $this->artisan('approval:install')
                ->expectsOutputToContain('Approval.Workflows.View')
                ->expectsOutputToContain('approval:process-outbox')
                ->assertSuccessful();
            $this->assertFileExists($target);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('approval:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));

            $this->artisan('approval:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
        } finally {
            File::delete($target);
        }
    }
}
