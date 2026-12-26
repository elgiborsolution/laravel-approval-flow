<?php

namespace ESolution\ApprovalFlow\Services;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\ApprovalFlow\Contracts\SlaAction;
use ESolution\ApprovalFlow\Models\ApprovalSlaRule;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SlaService
{
    /**
     * Check and enforce SLA rules on all pending tasks.
     *
     * A failing action is logged and reported (entry has an 'error' key) and does
     * not stop the remaining actions or tasks.
     */
    public function checkBreaches(): array
    {
        $breached = [];

        $overdueTasks = ApprovalTask::pending()
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->with(['step.slaRules' => fn ($q) => $q->where('is_active', true)->orderBy('priority')])
            ->get();

        foreach ($overdueTasks as $task) {
            $slaRules = $task->step?->slaRules ?? collect();

            foreach ($slaRules as $slaRule) {
                $breach = [
                    'task_id' => $task->id,
                    'instance_id' => $task->instance_id,
                    'sla_rule_id' => $slaRule->id,
                    'action' => $slaRule->action_key,
                    'overdue_hours' => now()->diffInHours($task->due_at),
                ];

                try {
                    // The action (and the services it calls) act in the task's tenant.
                    app(TenantResolver::class)->runAs($task->tenant_id, fn () => $this->executeAction($task, $slaRule));
                } catch (\Throwable $e) {
                    Log::error('ApprovalFlow SLA: action failed', $breach + ['exception' => $e]);
                    $breach['error'] = $e->getMessage();
                }

                $breached[] = $breach;
            }
        }

        return $breached;
    }

    /**
     * Execute an SLA action for a breached task.
     */
    protected function executeAction(ApprovalTask $task, ApprovalSlaRule $slaRule): void
    {
        $actionKey = $slaRule->action_key;
        $actionParams = $slaRule->action_params ?? [];

        // Validate params against schema
        $this->validateActionParams($actionKey, $actionParams);

        // Resolve action class from config
        $actions = config('approval-flow.sla_actions', []);

        if (! isset($actions[$actionKey])) {
            Log::warning(
                "ApprovalFlow SLA: unknown action key '{$actionKey}' for task {$task->id}. "
                .'Register it in approval-flow.sla_actions config.',
                ['task_id' => $task->id, 'sla_rule_id' => $slaRule->id]
            );

            throw new \RuntimeException(
                "SLA action '{$actionKey}' is not registered in approval-flow.sla_actions config"
            );
        }

        $actionClass = $actions[$actionKey];

        if (! class_exists($actionClass)) {
            Log::error(
                "ApprovalFlow SLA: action class '{$actionClass}' for key '{$actionKey}' does not exist.",
                ['task_id' => $task->id, 'sla_rule_id' => $slaRule->id]
            );

            throw new \RuntimeException(
                "SLA action class '{$actionClass}' does not exist"
            );
        }

        /** @var SlaAction $action */
        $action = app($actionClass);
        $action->execute($task->instance_id, $task->id, $actionParams);
    }

    /**
     * Validate SLA action parameters against configured schemas.
     */
    protected function validateActionParams(string $actionKey, array $params): void
    {
        $schemas = config('approval-flow.sla_action_schemas', []);

        if (! isset($schemas[$actionKey])) {
            return; // No schema defined
        }

        $validator = Validator::make($params, $schemas[$actionKey]);

        if ($validator->fails()) {
            throw new \InvalidArgumentException(
                "SLA action '{$actionKey}' invalid params: ".$validator->errors()->first()
            );
        }
    }
}
