<?php

namespace ESolution\ApprovalFlow\Contracts;

interface RuleEvaluator
{
    /**
     * Evaluate whether the given data matches an approval rule condition.
     *
     * @param  string  $conditionType  Type: 'action', 'field', 'field_detail'
     * @param  array  $conditionConfig  The rule's conditions JSON config
     * @param  array  $data  The incoming request data
     * @param  array  $detailData  Detail-level data (for field_detail rules)
     * @return bool True if the rule matches and approval is required
     */
    public function evaluate(string $conditionType, array $conditionConfig, array $data, array $detailData = []): bool;
}
