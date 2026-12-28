<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;
use ESolution\ApprovalFlow\Support\ApproverTenancy;

/** Key `requester_superior`: the users ApprovalFlow::resolveSuperiorUsing() returns for the requester that belong to the request's tenant. */
class RequesterSuperiorApproverResolver implements ContextAwareApproverResolver
{
    /** Without the request there is no requester. */
    public function resolve(array $params, ?string $tenantId = null): array
    {
        return [];
    }

    public function resolveWithContext(array $params, ApprovalContext $context): array
    {
        $callback = ApprovalFlow::superiorResolver();
        if ($callback === null) {
            // Never throw here: it would roll back the approval that advanced the request to this step.
            report(new \RuntimeException('The requester_superior approver resolver needs ApprovalFlow::resolveSuperiorUsing() in a service provider.'));

            return []; // empty => approval.needs_attention
        }
        if ($context->requesterId === null) {
            return [];
        }

        // Strict: only existing users of the request's tenant (the engine's filter alone keeps unknown/tenantless refs).
        return ApproverTenancy::strict(ApprovalFlow::toApprovers($callback($context->requesterId, $context->subject(), $context)), $context->tenantId);
    }
}
