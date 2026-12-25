<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;
use ESolution\ApprovalFlow\Contracts\AuthVerifier;
use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InstantApprovalService
{
    public function __construct(
        protected WorkflowEngine $workflowEngine,
        protected AuditService $auditService,
        protected AuthorizationService $authorizationService,
        protected ?AuthVerifier $authVerifier = null,
        protected ?ApprovableStateDriver $stateDriver = null,
        protected ?IdentityResolver $identityResolver = null,
    ) {}

    /** Binds a challenge to one actor and one instance. */
    protected function payloadHash(string $instanceId, string $actorType, string $actorId): string
    {
        return hash('sha256', json_encode([
            'instance_id' => $instanceId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => 'instant_approve',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Request a challenge for instant approval.
     */
    public function requestChallenge(
        string $instanceId,
        string $actorType,
        string $actorId,
    ): array {
        if (! $this->authVerifier) {
            throw new \RuntimeException('No auth verifier configured for instant approval');
        }

        $instance = ApprovalInstance::findOrFail($instanceId);

        // Service-level authorization: authority over every remaining step (or permission)
        $this->authorizationService->authorizeInstantApproval($instanceId);

        $payloadHash = $this->payloadHash($instance->id, $actorType, $actorId);

        return $this->authVerifier->createChallenge($actorType, $actorId, $payloadHash);
    }

    /**
     * Verify challenge and perform instant approval.
     */
    public function instantApprove(
        string $instanceId,
        string $challengeId,
        string $challengeResponse,
        ?string $comment = null,
        ?string $tenantId = null,
    ): ApprovalInstance {
        if (! $this->authVerifier) {
            throw new \RuntimeException('No auth verifier configured for instant approval');
        }

        // Verify the challenge (bound to the current actor and this instance)
        $actorType = $this->identityResolver?->getActorType() ?? 'system';
        $actorId = $this->identityResolver?->getActorId() ?? 'system';
        if (! $this->authVerifier->verify($challengeId, $challengeResponse, $actorType, $actorId, $this->payloadHash($instanceId, $actorType, $actorId))) {
            throw new \RuntimeException('Challenge verification failed');
        }

        // Service-level authorization: authority over every remaining step (or permission)
        $this->authorizationService->authorizeInstantApproval($instanceId);

        return DB::transaction(function () use ($instanceId, $comment, $tenantId) {
            $instance = ApprovalInstance::where('id', $instanceId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $instance->isPending()) {
                throw new \RuntimeException("Instance {$instanceId} is not pending");
            }

            // Auto-approve all pending tasks
            $instance->tasks()->where('state', 'pending')->update([
                'state' => 'auto_approved',
                'acted_at' => now(),
                'comment' => $comment ? "Instant: {$comment}" : 'Instant approval',
            ]);

            // Complete the instance
            $previousState = $instance->state;
            $instance->state = 'approved';
            $instance->current_step_id = null;
            $instance->version++;
            $instance->save();

            $this->auditService->log(
                instance: $instance,
                action: 'instant_approved',
                statusFrom: $previousState,
                statusTo: 'approved',
                comment: $comment,
            );

            $this->stateDriver?->setStatus($instance->approvable_type, $instance->approvable_id, 'approved');

            if (config('approval-flow.outbox.enabled', true)) {
                ApprovalOutbox::create([
                    'id' => Str::uuid()->toString(),
                    'tenant_id' => $tenantId ?? $instance->tenant_id,
                    'event_type' => 'approval.completed',
                    'payload' => [
                        'instance_id' => $instance->id,
                        'approvable_type' => $instance->approvable_type,
                        'approvable_id' => $instance->approvable_id,
                        'state' => 'approved',
                        'current_step_id' => null,
                    ],
                    'max_attempts' => config('approval-flow.outbox.max_attempts', 3),
                ]);
            }

            return $instance->fresh();
        });
    }
}
