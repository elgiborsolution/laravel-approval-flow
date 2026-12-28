<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\ApprovalContext;
use ESolution\ApprovalFlow\ApprovalFlow;
use ESolution\ApprovalFlow\Contracts\ContextAwareApproverResolver;

/** Key `requester_superior`: whoever ApprovalFlow::resolveSuperiorUsing() returns for the requester. */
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

        return ApprovalFlow::toApprovers($callback($context->requesterId, $context->subject(), $context));
    }
}
