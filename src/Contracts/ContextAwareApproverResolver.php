<?php

namespace ESolution\ApprovalFlow\Contracts;

use ESolution\ApprovalFlow\ApprovalContext;

/**
 * An ApproverResolver that also sees the request (requester, subject, step). The engine calls
 * resolveWithContext() when the resolver implements this; resolve() stays for 2.0 callers.
 * An empty result flags the request for attention (approval.needs_attention) instead of leaving it silent.
 */
interface ContextAwareApproverResolver extends ApproverResolver
{
    /**
     * @param  array  $params  resolver_params of the step
     * @return array<int, array{type: string, id: string}>
     */
    public function resolveWithContext(array $params, ApprovalContext $context): array;
}
