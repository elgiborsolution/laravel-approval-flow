<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ESolution\ApprovalFlow\Models\ApprovalSetting;
use ESolution\ApprovalFlow\Services\ConfigResolver;
use ESolution\ApprovalFlow\Tests\TestCase;

class ConfigResolverTest extends TestCase
{
    protected ConfigResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new ConfigResolver;
    }

    public function test_returns_config_file_default_when_no_db_settings(): void
    {
        config(['approval-flow.approval_flow' => 'regular']);

        $result = $this->resolver->resolve('approval_flow');

        $this->assertEquals('regular', $result);
    }

    public function test_returns_provided_default_when_nothing_configured(): void
    {
        $result = $this->resolver->resolve('nonexistent_key', null, null, 'fallback');

        $this->assertEquals('fallback', $result);
    }

    public function test_system_global_overrides_config_default(): void
    {
        config(['approval-flow.approval_flow' => 'none']);

        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => null,
            'module' => null,
            'setting_key' => 'approval_flow',
            'setting_value' => 'regular',
        ]);

        $this->assertEquals('regular', $this->resolver->resolve('approval_flow'));
    }

    public function test_system_module_overrides_system_global(): void
    {
        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => null,
            'module' => null,
            'setting_key' => 'approval_flow',
            'setting_value' => 'none',
        ]);

        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => null,
            'module' => 'invoices',
            'setting_key' => 'approval_flow',
            'setting_value' => 'regular',
        ]);

        $this->assertEquals('regular', $this->resolver->resolve('approval_flow', null, 'invoices'));
    }

    public function test_tenant_global_overrides_system_module(): void
    {
        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => null,
            'module' => 'invoices',
            'setting_key' => 'approval_flow',
            'setting_value' => 'none',
        ]);

        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => 'tenant-1',
            'module' => null,
            'setting_key' => 'approval_flow',
            'setting_value' => 'instant',
        ]);

        $this->assertEquals('instant', $this->resolver->resolve('approval_flow', 'tenant-1', 'invoices'));
    }

    public function test_tenant_module_is_highest_priority(): void
    {
        // Insert all 4 levels
        foreach ([
            ['tenant_id' => null, 'module' => null, 'setting_value' => 'none'],
            ['tenant_id' => null, 'module' => 'invoices', 'setting_value' => 'none'],
            ['tenant_id' => 'tenant-1', 'module' => null, 'setting_value' => 'none'],
            ['tenant_id' => 'tenant-1', 'module' => 'invoices', 'setting_value' => 'instant'],
        ] as $row) {
            ApprovalSetting::create(array_merge($row, [
                'id' => fake()->uuid(),
                'setting_key' => 'approval_flow',
            ]));
        }

        $this->assertEquals('instant', $this->resolver->resolve('approval_flow', 'tenant-1', 'invoices'));
    }

    public function test_resolve_mode_returns_valid_modes(): void
    {
        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => null,
            'module' => null,
            'setting_key' => 'approval_flow',
            'setting_value' => 'instant',
        ]);

        $this->assertEquals('instant', $this->resolver->resolveMode());
    }

    public function test_resolve_mode_returns_none_for_invalid_values(): void
    {
        ApprovalSetting::create([
            'id' => fake()->uuid(),
            'tenant_id' => null,
            'module' => null,
            'setting_key' => 'approval_flow',
            'setting_value' => 'bogus',
        ]);

        $this->assertEquals('none', $this->resolver->resolveMode());
    }

    public function test_set_creates_new_setting(): void
    {
        $this->resolver->set('approval_flow', 'regular');

        $this->assertDatabaseHas('approval_settings', [
            'setting_key' => 'approval_flow',
            'setting_value' => 'regular',
            'tenant_id' => null,
            'module' => null,
        ]);
    }

    public function test_set_updates_existing_setting(): void
    {
        $this->resolver->set('approval_flow', 'none');
        $this->resolver->set('approval_flow', 'regular');

        $this->assertDatabaseCount('approval_settings', 1);
        $this->assertEquals('regular', $this->resolver->resolve('approval_flow'));
    }

    public function test_set_rejects_reserved_sentinel_tenant(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->resolver->set('key', 'value', '__SYSTEM__');
    }

    public function test_set_rejects_reserved_sentinel_module(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->resolver->set('key', 'value', null, '__GLOBAL__');
    }
}
