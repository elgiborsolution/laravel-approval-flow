<?php

namespace ESolution\ApprovalFlow\Contracts;

interface SlaAction
{
    /**
     * Execute an SLA escalation action.
     *
     * @param  string  $instanceId  The approval instance UUID
     * @param  string  $taskId  The approval task UUID
     * @param  array  $params  Validated action parameters
     */
    public function execute(string $instanceId, string $taskId, array $params): void;
}
