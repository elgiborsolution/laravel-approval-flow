<?php

namespace ESolution\ApprovalFlow\Events;

use Illuminate\Foundation\Events\Dispatchable;
use InvalidArgumentException;

/**
 * Base of the outbox events (dispatched by approval:process-outbox). Delivery is at-least-once:
 * listeners must be idempotent on $instanceId + event class.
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

    final public function __construct(
        public readonly string $instanceId,
        public readonly string $approvableType,
        public readonly string $approvableId,
        public readonly string $state,
        public readonly ?string $currentStepId,
    ) {}

    /**
     * Builds the event of an outbox row. Called on the class of the type (or on ApprovalEvent itself).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidArgumentException unknown event type
     */
    public static function fromOutbox(string $type, array $payload): static
    {
        $class = self::TYPES[$type] ?? null;
        if ($class === null || ! is_a($class, static::class, true)) {
            throw new InvalidArgumentException("Unknown approval outbox event type '{$type}'.");
        }

        $event = new $class(
            (string) $payload['instance_id'],
            (string) $payload['approvable_type'],
            (string) $payload['approvable_id'],
            (string) $payload['state'],
            isset($payload['current_step_id']) ? (string) $payload['current_step_id'] : null,
        );

        return $event; // @phpstan-ignore return.type (is_a() above guarantees static)
    }
}
