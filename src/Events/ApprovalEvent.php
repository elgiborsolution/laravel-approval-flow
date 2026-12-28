<?php

namespace ESolution\ApprovalFlow\Events;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Support\ApprovableTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use InvalidArgumentException;

/**
 * Base of the outbox events (dispatched by approval:process-outbox, or in-process after commit when
 * `events.sync` is on). Delivery is at-least-once: listeners must be idempotent on $instanceId + event class.
 *
 * The action fields ($stepId ... $requesterId) are filled for the 2.1 action events (rejected, returned,
 * resubmitted) and null/empty on the 2.0 ones.
 */
abstract class ApprovalEvent
{
    use Dispatchable;

    /** Outbox `event_type` => event class. */
    public const TYPES = [
        'approval.submitted' => ApprovalSubmitted::class,
        'approval.step_advanced' => ApprovalStepAdvanced::class,
        'approval.completed' => ApprovalCompleted::class,
        'approval.needs_attention' => ApprovalNeedsAttention::class,
    ];

    /** 2.1 action events (`event_type` => class); kept apart so TYPES lists exactly the 2.0 set. */
    public const ACTION_TYPES = [
        'approval.rejected' => ApprovalRejected::class,
        'approval.returned' => ApprovalReturned::class,
        'approval.resubmitted' => ApprovalResubmitted::class,
    ];

    /**
     * Every outbox `event_type` => event class (TYPES + ACTION_TYPES).
     *
     * @return array<string, class-string<ApprovalEvent>>
     */
    public static function allTypes(): array
    {
        return self::TYPES + self::ACTION_TYPES;
    }

    /**
     * @param  array<string, array{valid: bool, note?: string}>  $checklist
     */
    final public function __construct(
        public readonly string $instanceId,
        public readonly string $approvableType,
        public readonly string $approvableId,
        public readonly string $state,
        public readonly ?string $currentStepId,
        /** Tenant of the outbox row (null = system level); queued listeners pass it to TenantResolver::runAs(). */
        public readonly ?string $tenantId = null,
        /** Step the action was taken on. */
        public readonly ?string $stepId = null,
        public readonly ?string $stepKey = null,
        public readonly ?string $actorType = null,
        public readonly ?string $actorId = null,
        public readonly ?string $reason = null,
        public readonly array $checklist = [],
        public readonly ?string $requesterType = null,
        public readonly ?string $requesterId = null,
    ) {}

    /** The approval instance (one query). */
    public function instance(): ApprovalInstance
    {
        return ApprovalInstance::findOrFail($this->instanceId);
    }

    /** The approvable model, when its type is registered (approvable_types / morph map). */
    public function subject(): ?Model
    {
        $class = ApprovableTypes::resolve($this->approvableType);

        return $class ? $class::find($this->approvableId) : null;
    }

    /**
     * Builds the event of an outbox row. Called on the class of the type (or on ApprovalEvent itself).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidArgumentException unknown event type or malformed payload
     */
    public static function fromOutbox(string $type, array $payload, ?string $tenantId = null): static
    {
        $class = self::allTypes()[$type] ?? null;
        if ($class === null || ! is_a($class, static::class, true)) {
            throw new InvalidArgumentException("Unknown approval outbox event type '{$type}'.");
        }
        foreach (['instance_id', 'approvable_type', 'approvable_id', 'state'] as $key) {
            if (! isset($payload[$key]) || ! is_scalar($payload[$key])) {
                throw new InvalidArgumentException("Malformed approval outbox payload: '{$key}' is missing.");
            }
        }
        $optional = [];
        foreach (['current_step_id', 'step_id', 'step_key', 'actor_type', 'actor_id', 'reason', 'requester_type', 'requester_id'] as $key) {
            $value = $payload[$key] ?? null;
            if ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException("Malformed approval outbox payload: '{$key}' is not a scalar.");
            }
            $optional[$key] = $value === null ? null : (string) $value;
        }
        $checklist = $payload['checklist'] ?? [];
        if (! is_array($checklist)) {
            throw new InvalidArgumentException("Malformed approval outbox payload: 'checklist' is not an object.");
        }

        $event = new $class(
            (string) $payload['instance_id'],
            (string) $payload['approvable_type'],
            (string) $payload['approvable_id'],
            (string) $payload['state'],
            $optional['current_step_id'],
            $tenantId,
            $optional['step_id'],
            $optional['step_key'],
            $optional['actor_type'],
            $optional['actor_id'],
            $optional['reason'],
            $checklist,
            $optional['requester_type'],
            $optional['requester_id'],
        );

        return $event; // @phpstan-ignore return.type (is_a() above guarantees static)
    }
}
