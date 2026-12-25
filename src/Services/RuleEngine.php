<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Models\ApprovalRule;

class RuleEngine
{
    /**
     * Evaluate if any active rule matches the given action/data/detail.
     * Returns the first matching rule, or null if no rules match.
     */
    public function evaluate(
        string $module,
        string $action,
        array $data = [],
        array $detailData = [],
        ?string $tenantId = null
    ): ?ApprovalRule {
        $rules = $this->getActiveRules($module, $tenantId);

        foreach ($rules as $rule) {
            if ($this->matches($rule, $action, $data, $detailData)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Get all active rules for a module, ordered by priority.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ApprovalRule>
     */
    protected function getActiveRules(string $module, ?string $tenantId = null): \Illuminate\Database\Eloquent\Collection
    {
        return ApprovalRule::active()
            ->where('module', $module)
            ->where(function ($query) use ($tenantId) {
                $query->where('tenant_id', $tenantId)
                    ->orWhereNull('tenant_id');
            })
            ->orderBy('priority')
            ->orderByRaw('tenant_id IS NULL ASC') // Tenant-specific rules first
            ->get();
    }

    /**
     * Check if a single rule matches the given context.
     */
    protected function matches(ApprovalRule $rule, string $action, array $data, array $detailData): bool
    {
        $conditions = $rule->conditions ?? [];
        $conditionType = $rule->condition_type;

        return match ($conditionType) {
            'action' => $this->evaluateActionCondition($conditions, $action),
            'field' => $this->evaluateFieldCondition($conditions, $data),
            'field_detail' => $this->evaluateFieldDetailCondition($conditions, $data, $detailData),
            default => false,
        };
    }

    /**
     * Action condition: matches if the action name equals the configured action.
     * Example conditions: {"action": "create"} or {"actions": ["create", "update"]}
     */
    protected function evaluateActionCondition(array $conditions, string $action): bool
    {
        if (isset($conditions['action'])) {
            return $conditions['action'] === $action;
        }

        if (isset($conditions['actions']) && is_array($conditions['actions'])) {
            return in_array($action, $conditions['actions']);
        }

        return false;
    }

    /**
     * Field condition: matches if a field in the data meets the operator/value condition.
     * Example conditions: {"field": "amount", "operator": ">", "value": 10000000}
     */
    protected function evaluateFieldCondition(array $conditions, array $data): bool
    {
        $field = $conditions['field'] ?? null;
        $operator = $conditions['operator'] ?? '=';
        $conditionValue = $conditions['value'] ?? null;

        if (! $field || ! array_key_exists($field, $data)) {
            return false;
        }

        $fieldValue = $data[$field];

        return $this->compareValues($fieldValue, $operator, $conditionValue);
    }

    /**
     * Field detail condition: matches if any detail row has a field meeting the condition.
     * Example conditions: {"field": "item_price", "operator": ">=", "value": 5000000}
     */
    protected function evaluateFieldDetailCondition(array $conditions, array $data, array $detailData): bool
    {
        // First check if there's a header-level condition
        if (isset($conditions['header'])) {
            if (! $this->evaluateFieldCondition($conditions['header'], $data)) {
                return false;
            }
        }

        // Then check detail rows
        $field = $conditions['field'] ?? null;
        $operator = $conditions['operator'] ?? '=';
        $conditionValue = $conditions['value'] ?? null;

        if (! $field) {
            return false;
        }

        foreach ($detailData as $detail) {
            if (! is_array($detail) || ! array_key_exists($field, $detail)) {
                continue;
            }

            if ($this->compareValues($detail[$field], $operator, $conditionValue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compare two values using an operator.
     */
    protected function compareValues(mixed $actual, string $operator, mixed $expected): bool
    {
        // Plain decimal operands are compared exactly; float casts misroute at precision edges.
        if (in_array($operator, ['=', '==', '!=', '>', '>=', '<', '<='], true)
            && ($cmp = $this->decimalCompare($actual, $expected)) !== null) {
            return match ($operator) {
                '=', '==' => $cmp === 0,
                '!=' => $cmp !== 0,
                '>' => $cmp > 0,
                '>=' => $cmp >= 0,
                '<' => $cmp < 0,
                '<=' => $cmp <= 0,
            };
        }

        return match ($operator) {
            '=' => $actual == $expected,
            '==' => $actual == $expected,
            '===' => $actual === $expected,
            '!=' => $actual != $expected,
            '!==' => $actual !== $expected,
            '>' => (float) $actual > (float) $expected,
            '>=' => (float) $actual >= (float) $expected,
            '<' => (float) $actual < (float) $expected,
            '<=' => (float) $actual <= (float) $expected,
            'in' => is_array($expected) && in_array($actual, $expected),
            'not_in' => is_array($expected) && ! in_array($actual, $expected),
            'contains' => is_string($actual) && is_string($expected) && str_contains($actual, $expected),
            default => false,
        };
    }

    /**
     * bccomp() result for two plain decimal operands (no exponent/INF/NaN), or null.
     */
    protected function decimalCompare(mixed $a, mixed $b): ?int
    {
        $a = $this->toPlainDecimal($a);
        $b = $this->toPlainDecimal($b);
        if ($a === null || $b === null) {
            return null;
        }

        $scale = max(strlen(explode('.', $a)[1] ?? ''), strlen(explode('.', $b)[1] ?? ''));

        return bccomp($a, $b, $scale);
    }

    protected function toPlainDecimal(mixed $value): ?string
    {
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }
        if (! preg_match('/^\s*([+-]?)(\d*)(?:\.(\d*))?\s*$/', (string) $value, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }

        return ($m[1] === '-' ? '-' : '').($m[2] === '' ? '0' : $m[2]).(($m[3] ?? '') !== '' ? '.'.$m[3] : '');
    }
}
