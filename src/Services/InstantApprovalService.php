<?php

namespace ESolution\ApprovalFlow\Services;

use ESolution\ApprovalFlow\Contracts\AuthVerifier;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use Illuminate\Support\Facades\DB;

class InstantApprovalService
{
    public function __construct(
        protected WorkflowEngine $workflowEngine,
        protected AuditService $auditService,
        protected AuthorizationService $authorizationService,
        protected ?AuthVerifier $authVerifier = null,
    ) {}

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

        // Service-level authorization: verify actor is an eligible approver
        $this->authorizationService->authorizeInstanceApprover($instanceId);

        // Create payload hash (binds challenge to this specific approval action)
        $payloadHash = hash('sha256', json_encode([
            'instance_id' => $instance->id,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => 'instant_approve',
        ], JSON_THROW_ON_ERROR));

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

        // Verify the challenge
        if (! $this->authVerifier->verify($challengeId, $challengeResponse)) {
            throw new \RuntimeException('Challenge verification failed');
        }

        // Service-level authorization: verify actor is an eligible approver
        $this->authorizationService->authorizeInstanceApprover($instanceId);

        return DB::transaction(function () use ($instanceId, $comment) {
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

            return $instance->fresh();
        });
    }
}
