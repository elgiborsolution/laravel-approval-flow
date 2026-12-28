<?php

namespace ESolution\ApprovalFlow;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalWorkflowStep;
use ESolution\ApprovalFlow\Support\ApprovableTypes;
use Illuminate\Database\Eloquent\Model;

/** What a ContextAwareApproverResolver knows about the request whose step it resolves. */
final class ApprovalContext
{
    private ?Model $subject = null;

    private bool $subjectLoaded = false;

    public function __construct(
        public readonly string $instanceId,
        public readonly ?string $tenantId,
        public readonly ?string $requesterType,
        public readonly ?string $requesterId,
        public readonly string $approvableType,
        public readonly string $approvableId,
        public readonly ApprovalWorkflowStep $step,
    ) {}

    public static function for(ApprovalInstance $instance, ApprovalWorkflowStep $step, ?string $tenantId = null): self
    {
        return new self(
            $instance->id,
            $tenantId ?? $instance->tenant_id,
            $instance->submitted_by_type,
            $instance->submitted_by_id === null ? null : (string) $instance->submitted_by_id,
            $instance->approvable_type,
            $instance->approvable_id,
            $step,
        );
    }

    /** The approvable model (loaded once, only for registered approvable types), or null. */
    public function subject(): ?Model
    {
        if (! $this->subjectLoaded) {
            $class = ApprovableTypes::resolve($this->approvableType);
            $this->subject = $class ? $class::find($this->approvableId) : null;
            $this->subjectLoaded = true;
        }

        return $this->subject;
    }
}
