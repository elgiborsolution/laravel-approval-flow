<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Models\ApprovalSetting;

class ConfigResolver
{
    /**
     * Resolve a setting value using 5-level precedence:
     * 1. tenant+module (most specific)
     * 2. tenant global (module=null)
     * 3. system+module (tenant=null)
     * 4. system global (tenant=null, module=null)
     * 5. config file (package default)
     */
    public function resolve(string $key, ?string $tenantId = null, ?string $module = null, mixed $default = null): mixed
    {
        // Level 1: tenant + module
        if ($tenantId && $module) {
            $value = $this->findSetting($key, $tenantId, $module);
            if ($value !== null) {
                return $value;
            }
        }

        // Level 2: tenant global
        if ($tenantId) {
            $value = $this->findSetting($key, $tenantId, null);
            if ($value !== null) {
                return $value;
            }
        }

        // Level 3: system + module
        if ($module) {
            $value = $this->findSetting($key, null, $module);
            if ($value !== null) {
                return $value;
            }
        }

        // Level 4: system global
        $value = $this->findSetting($key, null, null);
        if ($value !== null) {
            return $value;
        }

        // Level 5: config file default
        return config("approval-flow.{$key}", $default);
    }

    /**
     * Resolve the approval mode for a given context.
     */
    public function resolveMode(?string $tenantId = null, ?string $module = null): string
    {
        // First try DB-level settings with 5-level precedence
        $mode = $this->resolve('approval_flow', $tenantId, $module);

        // Fall back to config file default_mode if no DB setting found
        if ($mode === null) {
            $mode = config('approval-flow.default_mode', 'none');
        }

        return in_array($mode, ['instant', 'regular', 'none']) ? $mode : 'none';
    }

    /**
     * Set a configuration value at a specific level.
     */
    public function set(string $key, string $value, ?string $tenantId = null, ?string $module = null): void
    {
        $sentinelTenant = config('approval-flow.sentinel_tenant', '__SYSTEM__');
        $sentinelModule = config('approval-flow.sentinel_module', '__GLOBAL__');

        // Guard against reserved sentinel values
        if ($tenantId && $this->isReservedSentinel($tenantId)) {
            throw new \InvalidArgumentException("Tenant ID '{$tenantId}' uses a reserved sentinel value");
        }
        if ($module && $this->isReservedSentinel($module)) {
            throw new \InvalidArgumentException("Module '{$module}' uses a reserved sentinel value");
        }

        $tenantKey = $tenantId ?? $sentinelTenant;
        $moduleKey = $module ?? $sentinelModule;

        ApprovalSetting::updateOrCreate(
            [
                'tenant_key' => $tenantKey,
                'module_key' => $moduleKey,
                'setting_key' => $key,
            ],
            [
                'tenant_id' => $tenantId,
                'module' => $module,
                'setting_value' => $value,
            ]
        );
    }

    protected function findSetting(string $key, ?string $tenantId, ?string $module): ?string
    {
        $query = ApprovalSetting::where('setting_key', $key);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        if ($module !== null) {
            $query->where('module', $module);
        } else {
            $query->whereNull('module');
        }

        $setting = $query->first();

        return $setting?->setting_value;
    }

    protected function isReservedSentinel(string $value): bool
    {
        return (bool) preg_match('/^__[A-Z_]+__$/', $value);
    }
}
